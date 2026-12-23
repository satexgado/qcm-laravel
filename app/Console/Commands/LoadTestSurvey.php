<?php

namespace App\Console\Commands;

use App\Models\Survey;
use App\Models\SurveyItem;
use App\Services\SurveyHost;
use Illuminate\Console\Command;

/**
 * Test de charge du module Sondages, comme `qcm:loadtest` pour le QCM : N téléphones simulés (curl_multi) qui rejoignent une
 * session en direct, interrogent le serveur au rythme que CELUI-CI leur demande (en-tête X-Poll), répondent, posent des questions
 * et votent, pendant qu'un animateur simulé ouvre les questions, affiche les résultats et passe à la suivante.
 *
 * À lancer sur la machine du serveur (il écrit dans la même base que le serveur testé) et PAS pendant une vraie session :
 * il crée son propre sondage « LOADTEST » et le supprime à la fin (sauf --keep). Les vrais sondages ne sont pas touchés.
 * Les adresses IP : tous les participants simulés partagent celle de cette machine ; la limite « 120 arrivées par minute et par IP »
 * s'applique donc (étalez les arrivées avec --ramp, ou utilisez --users ≤ 120 avec le --ramp par défaut).
 */
class LoadTestSurvey extends Command
{
    protected $signature = 'qcm:loadtest-survey
        {--url= : Adresse du serveur à tester (ex. http://192.168.1.8:8080)}
        {--users=100 : Nombre de téléphones simulés}
        {--duration=120 : Durée de la session simulée (secondes)}
        {--ramp= : Étalement des arrivées (secondes ; défaut = 0,7 s par participant)}
        {--votes=3 : Nombre maximal de votes Q&R par téléphone (3 = usage normal ; 50 = test de saturation)}
        {--think=2-8 : Pause avant de répondre à une question ouverte, en secondes (min-max)}
        {--timeout=20 : Délai maximal d\'une requête (secondes)}
        {--label= : Nom de la mesure dans le rapport}
        {--keep : Ne pas supprimer le sondage de test à la fin}';

    protected $description = 'Test de charge Sondages : N téléphones simulés en session en direct (relevés, réponses, Q&R, votes).';

    private const ITEMS = [
        [SurveyItem::SINGLE, 'Quel outil utilisez-vous le plus ?'],
        [SurveyItem::SCALE, 'Note de 1 à 5 : cet atelier ?'],
        [SurveyItem::WORDS, 'Un mot pour résumer la journée'],
        [SurveyItem::TEXT, 'Une remarque libre ?'],
    ];

    /** @var array<string, list<float>> */
    private array $lat = [];

    /** @var array<string, array<string, int>> */
    private array $codes = [];

    private int $requests = 0;

    private int $maxVotes = 3;

    public function handle(SurveyHost $host): int
    {
        if (! extension_loaded('curl')) {
            $this->error("L'extension PHP curl est requise.");

            return self::FAILURE;
        }
        $url = rtrim((string) ($this->option('url') ?: config('app.url')), '/');
        $n = max(1, (int) $this->option('users'));
        $dur = max(30, (int) $this->option('duration'));
        $ramp = $this->option('ramp') !== null ? max(1.0, (float) $this->option('ramp')) : max(10.0, $n * 0.7);
        $timeout = max(5, (int) $this->option('timeout'));
        $this->maxVotes = max(0, (int) $this->option('votes'));
        [$tmin, $tmax] = array_map('floatval', array_pad(explode('-', (string) $this->option('think'), 2), 2, null)) + [2.0, 8.0];
        $tmax = max($tmin, $tmax ?: $tmin);

        $survey = $this->makeSurvey();
        $items = $survey->items()->with('options')->orderBy('position')->get();
        $this->info("Sondage de test {$survey->join_code} · {$n} téléphones · {$dur} s · arrivées sur ".round($ramp).' s · '.$url);

        try {
            $this->run_($host, $survey, $items, $url, $n, $dur, $ramp, $timeout, [$tmin, $tmax]);
        } finally {
            if ($this->option('keep')) {
                $this->warn("Sondage conservé (--keep) : code {$survey->join_code}.");
            } else {
                $survey->delete();
            }
        }

        return $this->report($n, $dur) ? self::SUCCESS : self::FAILURE;
    }

    private function makeSurvey(): Survey
    {
        $s = Survey::create(['title' => 'LOADTEST', 'mode' => Survey::MODE_DIRECT, 'status' => Survey::OPEN, 'opened_at' => now(),
            'qa_enabled' => true, 'qa_moderation' => Survey::QA_DIRECT, 'results_policy' => Survey::RESULTS_HOST,
            'device_limit' => false]);   // tous les téléphones simulés partent de la même adresse
        foreach (self::ITEMS as $pos => [$type, $text]) {
            $it = SurveyItem::create(['survey_id' => $s->id, 'position' => $pos, 'type' => $type, 'text' => $text, 'config' => $type === SurveyItem::SCALE ? ['low' => 'Faible', 'high' => 'Fort'] : null]);
            if ($type === SurveyItem::SINGLE) {
                foreach (['Excel', 'Word', 'PowerPoint', 'Access'] as $k => $l) {
                    $it->options()->create(['position' => $k, 'label' => $l]);
                }
            }
        }

        return $s;
    }

    /** @param \Illuminate\Support\Collection<int, SurveyItem> $items */
    private function run_(SurveyHost $host, Survey $survey, $items, string $url, int $n, int $dur, float $ramp, int $timeout, array $think): void
    {
        $base = $url.'/s/'.$survey->join_code;
        $t0 = microtime(true);
        $users = [];
        for ($i = 0; $i < $n; $i++) {
            $users[$i] = ['token' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='), 'at' => $t0 + $ramp * $i / $n, 'next' => 0.0, 'joined' => false, 'ver' => null,
                'poll' => 3.0, 'busy' => false, 'queue' => [], 'done' => [], 'asked' => false, 'voted' => [], 'items' => [], 'qa' => []];
        }

        // Déroulé de l'animateur : démarrage, puis pour chaque question : ouvrir → résultats → fermer → suivante.
        $slot = ($dur - 10) / count(self::ITEMS);
        $script = [[$t0 + 2, 'start']];
        foreach ($items as $k => $it) {
            $o = $t0 + 8 + $k * $slot;
            $script[] = [$o, 'open', $it];
            $script[] = [$o + $slot * 0.6, 'results'];
            $script[] = [$o + $slot * 0.9, 'close'];
        }
        $script[] = [$t0 + $dur, 'end'];

        $mh = curl_multi_init();
        $inflight = [];
        $endAt = $t0 + $dur + 5;
        $bar = $this->output->createProgressBar($dur + 5);
        $lastBar = 0;

        while (true) {
            $now = microtime(true);
            if ($now > $endAt) {
                break;
            }
            while ($script && $script[0][0] <= $now) {
                [, $act, $arg] = $script[0] + [2 => null];
                array_shift($script);
                $survey->refresh();
                match ($act) {
                    'start' => $host->start($survey),
                    'open' => $host->openItem($survey, $arg),
                    'results' => $host->showResults($survey, true),
                    'close' => $host->closeItem($survey),
                    'end' => $host->end($survey),
                };
            }

            foreach ($users as $i => &$u) {
                if ($u['busy'] || $u['at'] > $now) {
                    continue;
                }
                [$method, $path, $body, $kind] = $this->nextRequest($u);
                $ch = curl_init($base.$path);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout,
                    CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'X-Device: '.$u['token']],
                    CURLOPT_FORBID_REUSE => true, CURLOPT_FRESH_CONNECT => true]);
                if ($body !== null) {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
                }
                curl_multi_add_handle($mh, $ch);
                $u['busy'] = true;
                $inflight[(int) $ch] = [$ch, $i, $kind, microtime(true)];
            }
            unset($u);

            curl_multi_exec($mh, $running);
            curl_multi_select($mh, 0.05);
            while (($info = curl_multi_info_read($mh)) !== false) {
                [$ch, $i, $kind, $started] = $inflight[(int) $info['handle']];
                unset($inflight[(int) $info['handle']]);
                $ms = (microtime(true) - $started) * 1000;
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $raw = (string) curl_multi_getcontent($ch);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                $this->requests++;
                $this->lat[$kind][] = $ms;
                $key = $info['result'] !== CURLE_OK ? 'réseau' : (string) $status;
                $this->codes[$kind][$key] = ($this->codes[$kind][$key] ?? 0) + 1;
                $this->onResponse($users[$i], $kind, $status, $raw, $info['result'] === CURLE_OK, $think);
                $users[$i]['busy'] = false;
            }
            if ((int) ($now - $t0) > $lastBar) {
                $bar->advance((int) ($now - $t0) - $lastBar);
                $lastBar = (int) ($now - $t0);
            }
        }
        $bar->finish();
        $this->newLine();
        curl_multi_close($mh);
    }

    /** @return array{0: string, 1: string, 2: ?array, 3: string} */
    private function nextRequest(array &$u): array
    {
        if (! $u['joined']) {
            return ['POST', '/join', (object) [], 'join'];
        }
        // une action planifiée et échue (réponse, question, vote) passe avant le relevé suivant
        foreach ($u['queue'] as $k => $a) {
            if ($a['at'] <= microtime(true)) {
                unset($u['queue'][$k]);

                return $a['req'];
            }
        }

        $u['next'] = microtime(true) + $u['poll'] * (0.85 + mt_rand(0, 30) / 100);   // minuterie du relevé : indépendante des actions

        return ['GET', '/etat'.($u['ver'] ? '?v='.rawurlencode($u['ver']) : ''), null, 'etat'];
    }

    private function onResponse(array &$u, string $kind, int $status, string $raw, bool $ok, array $think): void
    {
        $headerEnd = strpos($raw, "\r\n\r\n");
        $headers = $headerEnd === false ? '' : substr($raw, 0, $headerEnd);
        $body = $headerEnd === false ? '' : substr($raw, $headerEnd + 4);
        if ($ok && preg_match('/^X-Poll:\s*(\d+)/mi', $headers, $m)) {
            $u['poll'] = (float) $m[1];
        }
        if (! $u['joined']) {
            $u['at'] = microtime(true) + ($kind === 'join' && ! $ok ? 1.0 : 0.05);   // nouvelle tentative d'arrivée
        }

        if (! $ok || ! in_array($status, [200], true) || ! in_array($kind, ['join', 'etat'], true)) {
            $this->reschedule($u);

            return;
        }
        $j = json_decode($body, true);
        if (! is_array($j)) {
            $this->reschedule($u);

            return;
        }
        $u['joined'] = $u['joined'] || $kind === 'join';
        $u['ver'] = $j['version'] ?? null;
        $u['qa'] = array_column($j['qa'] ?? [], 'id');
        $now = microtime(true);

        foreach ($j['items'] ?? [] as $it) {
            if (($it['status'] ?? '') !== 'ouverte' || isset($u['done'][$it['id']])) {
                continue;
            }
            $u['done'][$it['id']] = true;
            $payload = ['item_id' => $it['id']] + match ($it['type']) {
                SurveyItem::SINGLE => ['options' => [$it['options'][array_rand($it['options'])]['id']]],
                SurveyItem::SCALE => ['number' => mt_rand(1, 5)],
                SurveyItem::WORDS => ['words' => array_slice(['formation', 'équipe', 'projet', 'leadership', 'réseau', 'impact'], mt_rand(0, 3), mt_rand(1, 3))],
                default => ['text' => 'Très bien, merci '.mt_rand(1, 99)],
            };
            $u['queue'][] = ['at' => $now + $think[0] + mt_rand(0, 1000) / 1000 * ($think[1] - $think[0]), 'req' => ['PUT', '/reponse', $payload, 'answer']];
        }
        if (! $u['asked'] && mt_rand(1, 100) <= 6) {   // ≈ 6 % des téléphones posent une question à chaque relevé jusqu'à en avoir posé une
            $u['asked'] = true;
            $u['queue'][] = ['at' => $now + mt_rand(1, 10), 'req' => ['POST', '/question', ['text' => 'Question simulée n° '.mt_rand(100, 999).' ?'], 'ask']];
        }
        foreach ($u['qa'] as $id) {
            if (! isset($u['voted'][$id]) && count($u['voted']) < $this->maxVotes && mt_rand(1, 100) <= 10) {
                $u['voted'][$id] = true;
                $u['queue'][] = ['at' => $now + mt_rand(1, 8), 'req' => ['PUT', "/question/{$id}/vote", ['voted' => true], 'vote']];
            }
        }
        $this->reschedule($u);
    }

    /** Prochaine échéance d'un téléphone : la première entre son prochain relevé et sa prochaine action planifiée. */
    private function reschedule(array &$u): void
    {
        if (! $u['joined']) {
            return;
        }
        if ($u['next'] <= 0.0) {
            $u['next'] = microtime(true) + $u['poll'] * (0.85 + mt_rand(0, 30) / 100);
        }
        $at = $u['next'];
        foreach ($u['queue'] as $a) {
            $at = min($at, $a['at']);
        }
        $u['at'] = $at;
    }

    private function report(int $n, int $dur): bool
    {
        $rows = [];
        $bad = 0;
        $expect = ['join' => [200], 'etat' => [200, 204], 'answer' => [200, 409], 'ask' => [200, 409], 'vote' => [200, 409]];   // 409 = question ou session fermée par l'animateur pendant l'envoi : refus normal
        foreach ($this->lat as $kind => $v) {
            sort($v);
            $c = count($v);
            $p = fn (float $q) => $v[min($c - 1, (int) floor($q * $c))];
            $errs = 0;
            foreach ($this->codes[$kind] as $code => $k) {
                if (! in_array((int) $code, $expect[$kind] ?? [200], true)) {
                    $errs += $k;
                }
            }
            $bad += $errs;
            $rows[] = [$kind, $c, round($p(0.5)).' ms', round($p(0.95)).' ms', round($p(0.99)).' ms', round(max($v)).' ms', $errs, json_encode($this->codes[$kind])];
        }
        $this->table(['Requête', 'Nb', 'p50', 'p95', 'p99', 'max', 'Erreurs', 'Codes'], $rows);
        $this->line(sprintf('%d requêtes en %d s = %.1f requête/s en moyenne pour %d téléphones.', $this->requests, $dur, $this->requests / $dur, $n));
        $this->line($bad === 0 ? '<info>Aucune erreur.</info>' : "<error>{$bad} requête(s) en erreur.</error>");
        if ($this->option('label')) {
            $this->line('Mesure : '.$this->option('label'));
        }

        return $bad === 0;
    }
}
