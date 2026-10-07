<?php

namespace App\Console\Commands;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Participant;
use App\Services\InvitationService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Test de charge SANS rien à installer : N participants simulés, en parallèle (curl_multi), qui font exactement ce que
 * fait un navigateur : accueil → saisie du code → page du QCM → réponses espacées → validation → résultat.
 *
 * À lancer sur un serveur réellement démarré (Apache dédié), PAS pendant une vraie session : il crée des candidats
 * « LOADTEST » (supprimés à la fin) et refuse de démarrer si de vraies tentatives sont en cours (sauf --force).
 */
class LoadTest extends Command
{
    protected $signature = 'qcm:loadtest
        {--url= : Adresse du serveur à tester (ex. http://192.168.1.8:8080)}
        {--users=100 : Nombre de participants simulés}
        {--scenario=all : steady | start-burst | submit-burst | all}
        {--duration=60 : Durée de la phase de réponses du scénario « steady » (secondes)}
        {--think=3-8 : Pause entre deux actions d\'un participant, en secondes (min-max)}
        {--timeout=30 : Délai maximal d\'une requête (secondes)}
        {--offline-pct=0 : Pourcentage de participants qui perdent le réseau 15 s en cours de test (réponses envoyées en un lot au retour)}
        {--label= : Nom de la mesure dans le rapport (ex. avant, apres)}
        {--keep : Ne pas supprimer les données de test à la fin}
        {--force : Lancer même si de vraies tentatives sont en cours}';

    protected $description = 'Test de charge : simule N participants qui passent le QCM en parallèle et mesure latences et erreurs.';

    private const NOM = 'LOADTEST';

    /** Statut HTTP attendu par type de requête. */
    private const EXPECT = [
        'GET /' => 200, 'POST /evaluation' => 302, 'GET /attempt (page du QCM)' => 200, 'PUT sync' => 200, 'POST submit' => 200, 'GET result' => 200,
    ];

    private int $timeout = 30;

    public function handle(): int
    {
        if (! extension_loaded('curl')) {
            $this->error("L'extension PHP curl est requise.");

            return self::FAILURE;
        }
        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/');
        $users = max(1, (int) $this->option('users'));
        $this->timeout = max(5, (int) $this->option('timeout'));
        [$tmin, $tmax] = array_map('floatval', array_pad(explode('-', (string) $this->option('think'), 2), 2, null)) + [3.0, 8.0];
        $tmax = max($tmin, $tmax ?: $tmin);

        $names = $this->option('scenario') === 'all' ? ['steady', 'start-burst', 'submit-burst'] : [(string) $this->option('scenario')];
        $defs = [
            // ramp = étalement des démarrages ; answer = durée des réponses ; spread = étalement des validations ; burst = tous valident ensemble
            'steady' => ['ramp' => 20, 'answer' => (int) $this->option('duration'), 'spread' => 10, 'burst' => false, 'think' => [$tmin, $tmax]],
            'start-burst' => ['ramp' => 5, 'answer' => 10, 'spread' => 5, 'burst' => false, 'think' => [2.0, 4.0]],
            'submit-burst' => ['ramp' => 15, 'answer' => 25, 'spread' => 3, 'burst' => true, 'think' => [$tmin, $tmax]],
        ];
        foreach ($names as $n) {
            if (! isset($defs[$n])) {
                $this->error("Scénario inconnu : {$n} (steady, start-burst, submit-burst, all).");

                return self::FAILURE;
            }
        }

        // Sécurité : ne pas perturber une vraie session
        $real = Attempt::where('status', Attempt::OPEN)
            ->where(fn ($q) => $q->whereNull('participant_id')->orWhereHas('participant', fn ($p) => $p->where('nom', '!=', self::NOM)))->count();
        if ($real > 0 && ! $this->option('force')) {
            $this->error("{$real} vraie(s) tentative(s) en cours : un test de charge les perturberait. Relancez avec --force si c'est voulu.");

            return self::FAILURE;
        }

        $probe = $this->probe($url);
        if ($probe !== null) {
            $this->error("Le serveur {$url} ne répond pas correctement : {$probe}");

            return self::FAILURE;
        }

        $this->info("Test de charge sur {$url} : {$users} participants, scénario(s) : ".implode(', ', $names));
        $all = [];
        $ok = true;
        foreach ($names as $name) {
            $this->cleanup();
            $this->newLine();
            $this->components->info("Scénario « {$name} »");
            $r = $this->scenario($name, $defs[$name], $url, $users);
            $r['verdict'] = $this->verdict($r);
            $ok = $ok && $r['verdict']['pass'];
            $all[] = $r;
            $this->report($r);
            if (! $this->option('keep')) {
                $this->cleanup();
            }
        }

        $dir = storage_path('app/loadtest');
        @mkdir($dir, 0775, true);
        $file = $dir.'/'.date('Ymd-His').($this->option('label') ? '-'.preg_replace('/[^A-Za-z0-9_-]+/', '_', $this->option('label')) : '').'.json';
        file_put_contents($file, json_encode(['url' => $url, 'users' => $users, 'label' => $this->option('label'), 'date' => date('c'), 'scenarios' => $all], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->newLine();
        $this->line("Rapport enregistré : {$file}");
        $ok ? $this->components->info('RÉSULTAT GLOBAL : RÉUSSI') : $this->components->error('RÉSULTAT GLOBAL : ÉCHEC (voir le détail ci-dessus)');

        return $ok ? self::SUCCESS : self::FAILURE;
    }

    private function probe(string $url): ?string
    {
        $ch = curl_init($url.'/');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_NOBODY => false]);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        return $err ?: ($code === 200 ? null : "HTTP {$code}");
    }

    private function cleanup(): void
    {
        Participant::where('nom', self::NOM)->delete(); // supprime aussi convocations et tentatives (cascade)
    }

    /** @return array<string, mixed> */
    private function scenario(string $name, array $def, string $url, int $n): array
    {
        $svc = app(InvitationService::class);
        $users = [];
        $t0 = microtime(true);
        for ($i = 1; $i <= $n; $i++) {
            try {
                $inv = $svc->create(self::NOM, 'U'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), TestType::Normale);
            } catch (ValidationException) {
                continue;
            }
            $u = new LoadUser($i, $inv->code, curl_init());
            curl_setopt_array($u->ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '', CURLOPT_COOKIEFILE => '', CURLOPT_USERAGENT => 'qcm-loadtest', CURLOPT_TCP_NODELAY => true,
            ]);
            $users[] = $u;
        }
        $count = count($users);
        $this->line("  {$count} convocations créées en ".round((microtime(true) - $t0) * 1000).' ms');

        $start = microtime(true);
        $barrier = $start + $def['ramp'] + $def['answer'];
        foreach ($users as $k => $u) {
            $u->nextAt = $start + ($def['ramp'] * $k / max(1, $count)) + mt_rand(0, 200) / 1000;
            $u->submitAt = $def['burst']
                ? $barrier + mt_rand(0, $def['spread'] * 1000) / 1000
                : $u->nextAt + $def['answer'] + mt_rand(0, $def['spread'] * 1000) / 1000;
        }

        $offlinePct = max(0, min(100, (int) $this->option('offline-pct')));
        foreach ($users as $k => $u) {
            if ($offlinePct > 0 && mt_rand(1, 100) <= $offlinePct) {
                $u->offlineFrom = $u->nextAt + $def['answer'] * 0.4;
                $u->offlineTo = $u->offlineFrom + 15;
            }
        }

        $mh = curl_multi_init();
        $lat = [];
        $err = [];
        $total = 0;
        $errTotal = 0;
        $running = 0;
        $lastLog = $start;
        $hardStop = $start + $def['ramp'] + $def['answer'] + $def['spread'] + 90;

        while (true) {
            $now = microtime(true);
            $pending = 0;
            foreach ($users as $u) {
                if ($u->state === 'done') {
                    continue;
                }
                $pending++;
                if (! $u->busy && $u->nextAt <= $now) {
                    if ($u->state === 'answer' && $now >= $u->submitAt) {
                        $u->state = 'submit';
                    }
                    if ($u->state === 'answer' && $now >= $u->offlineFrom && $now < $u->offlineTo) {
                        // Coupure simulée : l'utilisateur continue de répondre, rien n'est envoyé ; tout partira au retour du réseau.
                        $u->actions++;
                        $u->queued[] = $this->makeOp($u);
                        $u->nextAt = $now + $def['think'][0] + mt_rand(0, (int) (max(0, $def['think'][1] - $def['think'][0]) * 1000)) / 1000;
                        continue;
                    }
                    $this->send($u, $url, $mh);
                }
            }
            if ($pending === 0 || $now > $hardStop) {
                break;
            }

            do {
                $st = curl_multi_exec($mh, $running);
            } while ($st === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($mh)) {
                $ch = $info['handle'];
                $u = $this->owner($users, $ch);
                curl_multi_remove_handle($mh, $ch);
                $raw = (string) curl_multi_getcontent($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                $ms = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
                $hdr = substr($raw, 0, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));
                $body = substr($raw, (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE));
                $label = $u->label;
                $u->busy = false;
                $total++;
                $lat[$label][] = $ms;

                $sig = null;
                if ($info['result'] !== CURLE_OK) {
                    $sig = 'curl#'.$info['result'].' '.preg_replace('/ after \d+ ms/', '', curl_error($ch));
                } elseif ($code !== (self::EXPECT[$label] ?? 200)) {
                    $sig = "HTTP {$code}";
                } elseif (stripos($body, 'database is locked') !== false) {
                    $sig = 'database is locked';
                }
                if ($sig === null && stripos($body, 'SQLSTATE') !== false) {
                    $sig = 'SQLSTATE dans la réponse';
                }
                if ($sig !== null) {
                    $err[$label][$sig] = ($err[$label][$sig] ?? 0) + 1;
                    $errTotal++;
                    $u->failed = true;
                }
                $this->advance($u, $hdr, $body, $code, $def['think'], $sig !== null);
            }

            if ($now - $lastLog >= 5) {
                $lastLog = $now;
                $this->line(sprintf('  t=%3ds  participants actifs=%d  requêtes=%d  erreurs=%d', $now - $start, $pending, $total, $errTotal));
            }
            if ($running > 0) {
                curl_multi_select($mh, 0.02);
            } else {
                usleep(5000);
            }
        }

        $elapsed = microtime(true) - $start;
        $finished = 0;
        $failed = 0;
        foreach ($users as $u) {
            $finished += $u->state === 'done' && ! $u->failed ? 1 : 0;
            $failed += $u->failed ? 1 : 0;
            curl_close($u->ch);
        }
        curl_multi_close($mh);

        $stats = [];
        foreach ($lat as $label => $v) {
            sort($v);
            $stats[$label] = [
                'n' => count($v), 'erreurs' => array_sum($err[$label] ?? []),
                'p50' => round($this->pct($v, 50)), 'p95' => round($this->pct($v, 95)), 'p99' => round($this->pct($v, 99)), 'max' => round(end($v)),
            ];
        }

        return [
            'scenario' => $name, 'participants' => $count, 'duree_s' => round($elapsed, 1), 'requetes' => $total, 'req_par_s' => round($total / max(0.001, $elapsed), 1),
            'erreurs' => $errTotal, 'participants_ok' => $finished, 'participants_avec_erreur' => $failed, 'stats' => $stats, 'detail_erreurs' => $err,
        ];
    }

    private function owner(array $users, \CurlHandle $ch): LoadUser
    {
        foreach ($users as $u) {
            if ($u->ch === $ch) {
                return $u;
            }
        }
        throw new \LogicException('Poignée curl inconnue');
    }

    private function pct(array $sorted, float $p): float
    {
        if (! $sorted) {
            return 0;
        }

        return $sorted[min(count($sorted) - 1, (int) ceil($p / 100 * count($sorted)) - 1)];
    }

    /** Prépare et lance la prochaine requête du participant. */
    private function send(LoadUser $u, string $url, \CurlMultiHandle $mh): void
    {
        $json = ['Content-Type: application/json', 'Accept: application/json'];
        $headers = [];
        $method = 'GET';
        $path = '/';
        $body = null;

        switch ($u->state) {
            case 'home':
                $u->label = 'GET /';
                break;
            case 'evaluation':
                $u->label = 'POST /evaluation';
                $method = 'POST';
                $path = '/evaluation';
                $body = http_build_query(['_token' => $u->formToken, 'code' => $u->code]);
                $headers = ['Content-Type: application/x-www-form-urlencoded'];
                break;
            case 'page':
                $u->label = 'GET /attempt (page du QCM)';
                $path = '/attempt/'.$u->token;
                break;
            case 'answer':
                // Une action = une synchronisation : les modifications accumulées pendant une coupure partent en un seul lot.
                $u->actions++;
                $u->label = 'PUT sync';
                $method = 'PUT';
                $path = '/attempt/'.$u->token.'/sync';
                $headers = $json;
                $ops = array_merge($u->queued, [$this->makeOp($u)]);
                $u->queued = [];
                $body = json_encode(['ops' => $ops, 'pos' => mt_rand(0, max(0, count($u->items) - 1))]);
                break;
            case 'submit':
                $u->label = 'POST submit';
                $method = 'POST';
                $path = '/attempt/'.$u->token.'/submit';
                $headers = $json;
                $body = json_encode(['ops' => $u->queued]);
                $u->queued = [];
                break;            case 'result':
                $u->label = 'GET result';
                $path = '/attempt/'.$u->token.'/result';
                break;
        }

        curl_setopt($u->ch, CURLOPT_URL, $url.$path);
        curl_setopt($u->ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($u->ch, CURLOPT_HTTPHEADER, $headers);
        if ($method === 'GET') {
            curl_setopt($u->ch, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($u->ch, CURLOPT_POSTFIELDS, $body ?? '');
        }
        $u->busy = true;
        curl_multi_add_handle($mh, $u->ch);
    }

    /** Une modification aléatoire horodatée : réponse (le plus souvent) ou drapeau « à revoir ». */
    private function makeOp(LoadUser $u): array
    {
        $item = $u->items[array_rand($u->items)];
        $ts = (int) (microtime(true) * 1000);
        if ($u->actions % 7 === 0) {
            return ['q' => $item['q'], 'flag' => (bool) mt_rand(0, 1), 'ts' => $ts];
        }
        $opts = $item['opts'];
        shuffle($opts);
        $take = $item['type'] === 'm' ? mt_rand(1, min(2, count($opts))) : 1;

        return ['q' => $item['q'], 'opts' => array_slice($opts, 0, $take), 'ts' => $ts];
    }

    /** Applique la réponse reçue et planifie l'étape suivante. */
    private function advance(LoadUser $u, string $headers, string $body, int $code, array $think, bool $errored): void
    {
        $now = microtime(true);
        $wait = fn () => $now + $think[0] + mt_rand(0, (int) (max(0, $think[1] - $think[0]) * 1000)) / 1000;

        switch ($u->state) {
            case 'home':
                if (! preg_match('/name="_token" value="([^"]+)"/', $body, $m)) {
                    $u->failed = true;
                    $u->state = 'done';

                    return;
                }
                $u->formToken = $m[1];
                $u->state = 'evaluation';
                $u->nextAt = $now;
                break;
            case 'evaluation':
                if (! preg_match('#/attempt/([0-9A-Za-z]{26})#', $headers, $m)) {
                    $u->failed = true;
                    $u->state = 'done';

                    return;
                }
                $u->token = $m[1];
                $u->state = 'page';
                $u->nextAt = $now;
                break;
            case 'page':
                if (! preg_match('/name="csrf-token" content="([^"]+)"/', $body, $m)) {
                    $u->failed = true;
                    $u->state = 'done';

                    return;
                }
                $u->csrf = $m[1];
                $attempt = Attempt::where('token', $u->token)->first();
                $u->items = $attempt ? $attempt->items()->with('question')->get()->map(fn ($i) => ['q' => $i->question_id, 'type' => $i->question->type, 'opts' => $i->option_order])->all() : [];
                if (! $u->items) {
                    $u->failed = true;
                    $u->state = 'done';

                    return;
                }
                $u->state = 'answer';
                $u->nextAt = $wait();
                break;
            case 'answer':
                $u->nextAt = $wait();
                break;
            case 'submit':
                $u->state = 'result';
                $u->nextAt = $now;
                break;
            case 'result':
                $u->state = 'done';
                break;
        }
    }

    /** @return array{pass: bool, notes: array<int, string>} */
    private function verdict(array $r): array
    {
        $notes = [];
        if ($r['erreurs'] > 0) {
            $notes[] = $r['erreurs'].' erreur(s)';
        }
        if ($r['participants_ok'] < $r['participants']) {
            $notes[] = ($r['participants'] - $r['participants_ok']).' participant(s) n\'ont pas terminé';
        }
        $a = $r['stats']['PUT sync']['p95'] ?? 0;
        if ($a > 500) {
            $notes[] = "p95 d'une réponse = {$a} ms (> 500 ms)";
        }
        $s = $r['stats']['POST /evaluation']['p95'] ?? 0;
        if ($s > 2000) {
            $notes[] = "p95 du démarrage = {$s} ms (> 2000 ms)";
        }

        return ['pass' => $notes === [], 'notes' => $notes];
    }

    private function report(array $r): void
    {
        $rows = [];
        foreach ($r['stats'] as $label => $s) {
            $rows[] = [$label, $s['n'], $s['erreurs'], $s['p50'], $s['p95'], $s['p99'], $s['max']];
        }
        $this->table(['Requête', 'Nb', 'Erreurs', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms'], $rows);
        $this->line(sprintf('  %d participants · %.1f s · %d requêtes (%.1f req/s) · %d erreur(s) · %d/%d participants au bout',
            $r['participants'], $r['duree_s'], $r['requetes'], $r['req_par_s'], $r['erreurs'], $r['participants_ok'], $r['participants']));
        foreach ($r['detail_erreurs'] as $label => $sigs) {
            foreach ($sigs as $sig => $n) {
                $this->line("  <fg=red>ERREUR</> {$label} : {$sig} × {$n}");
            }
        }
        $r['verdict']['pass'] ? $this->components->info('  => RÉUSSI') : $this->components->error('  => ÉCHEC : '.implode(' ; ', $r['verdict']['notes']));
    }
}

/** État d'un participant simulé. */
final class LoadUser
{
    public string $state = 'home';

    public float $nextAt = 0;

    public float $submitAt = 0;

    public bool $busy = false;

    public bool $failed = false;

    public int $actions = 0;

    /** @var array<int, array> modifications accumulées pendant une coupure simulée */
    public array $queued = [];

    public float $offlineFrom = 0;

    public float $offlineTo = 0;

    public string $label = '';

    public ?string $formToken = null;

    public ?string $token = null;

    public ?string $csrf = null;

    /** @var array<int, array{q:int,type:string,opts:array<int,int>}> */
    public array $items = [];

    public function __construct(public int $i, public string $code, public \CurlHandle $ch)
    {
    }
}
