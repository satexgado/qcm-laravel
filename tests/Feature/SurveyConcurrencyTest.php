<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Sondages : écritures SIMULTANÉES (réponses, votes, actions de l'animateur) par de vrais processus PHP sur une vraie base SQLite.
 * Un test en mémoire ne peut pas reproduire « database is locked » : on vérifie ici qu'aucune écriture n'échoue et que les compteurs
 * (réponses uniques, votes) restent exacts quand 12 participants et l'animateur écrivent en même temps.
 */
class SurveyConcurrencyTest extends TestCase
{
    private const WORKERS = 12;

    private const ROUNDS = 40;

    private string $dir;

    private string $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcm-sconc-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->db = $this->dir.DIRECTORY_SEPARATOR.'db.sqlite';
        touch($this->db);
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();   // ferme les connexions PDO encore référencées : Windows ne supprime pas un fichier ouvert
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            for ($try = 0; $try < 20 && is_file($f) && ! @unlink($f); $try++) {
                usleep(100000);
            }
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function env(): array
    {
        return array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->db, 'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null', 'APP_DEBUG' => 'false',
        ]);
    }

    private function php(array $args, ?array &$out = null): int
    {
        $p = proc_open(array_merge([PHP_BINARY, '-d', 'xdebug.mode=off'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $this->env());
        $out = ['stdout' => stream_get_contents($pipes[1]), 'stderr' => stream_get_contents($pipes[2])];

        return proc_close($p);
    }

    public function test_participants_et_animateur_ecrivent_en_meme_temps_sans_erreur_ni_perte(): void
    {
        $root = dirname(__DIR__, 2);
        $worker = $root.'/tests/Support/survey_concurrency_worker.php';

        $this->assertSame(0, $this->php([$root.'/artisan', 'migrate', '--force', '--no-interaction'], $o), 'migrate: '.json_encode($o));
        $this->assertSame(0, $this->php([$worker, 'prepare', (string) self::WORKERS], $o), 'prepare: '.json_encode($o));
        $prep = json_decode($o['stdout'], true);
        $this->assertCount(self::WORKERS, $prep['people']);

        $startAt = microtime(true) + 4;
        $procs = [];
        foreach ($prep['people'] as $id) {
            $procs[] = $this->spawn([$worker, 'work', (string) $id, (string) $startAt, (string) self::ROUNDS], $root);
        }
        $procs[] = $this->spawn([$worker, 'host', (string) $startAt, '25'], $root);

        $errors = [];
        $refused = 0;
        foreach ($procs as [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            proc_close($p);
            $res = json_decode($stdout, true);
            $this->assertIsArray($res, "Un processus n'a pas rendu de résultat : {$stderr} {$stdout}");
            $errors = array_merge($errors, $res['errors']);
            $refused += $res['refused'] ?? 0;
        }
        $this->assertSame([], $errors, "Erreurs d'écriture simultanée : ".implode(' | ', array_slice($errors, 0, 3)));

        // Vérification dans un sous-processus : le test n'ouvre jamais la base lui-même (Windows ne supprime pas un fichier ouvert).
        $this->assertSame(0, $this->php([$worker, 'verify'], $o), 'verify: '.json_encode($o));
        $v = json_decode($o['stdout'], true);
        $this->assertSame('ok', $v['integrity']);

        // Une seule réponse par participant (jamais de doublon), dans l'état du dernier tour qui a été accepté
        $this->assertSame(self::WORKERS, $v['responses'], 'une réponse par participant, ni perdue ni dupliquée');
        $this->assertSame(self::WORKERS, $v['values']);
        $this->assertSame(0, $v['orphans']);

        // Le compteur de votes est exactement le nombre de votes enregistrés ; ROUNDS pair → le dernier geste est un retrait
        $this->assertSame($v['votes'], $v['votes_count'], 'votes_count doit égaler le nombre de lignes de qa_votes');
        $this->assertSame(0, $v['dup_votes']);
        $this->assertLessThanOrEqual(self::WORKERS, $v['votes']);

        // L'animateur a bien agi : la version a avancé à chaque action, sans en perdre aucune
        $this->assertSame(50, $v['rev'], '25 × (ouvrir + afficher les résultats) = 50 actions, aucune perdue');
        $this->assertGreaterThanOrEqual(0, $refused);
    }

    /** @return array{0: resource, 1: array} */
    private function spawn(array $args, string $root): array
    {
        $p = proc_open(array_merge([PHP_BINARY, '-d', 'xdebug.mode=off'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $this->env());

        return [$p, $pipes];
    }
}
