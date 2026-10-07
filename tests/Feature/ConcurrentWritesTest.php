<?php

namespace Tests\Feature;

use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Écritures SIMULTANÉES sur une vraie base SQLite fichier, par de vrais processus PHP en parallèle
 * (un test en mémoire ne peut pas reproduire « database is locked »).
 *
 * Chaque processus = un participant qui enregistre ses réponses en rafale ET démarre de nouvelles tentatives
 * (grosse transaction) pendant que les autres écrivent : aucune erreur, aucune réponse perdue.
 */
class ConcurrentWritesTest extends TestCase
{
    private const WORKERS = 12;

    private const ROUNDS = 40;

    private string $dir;

    private string $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcm-conc-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->db = $this->dir.DIRECTORY_SEPARATOR.'db.sqlite';
        touch($this->db);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->db, 'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null', 'APP_DEBUG' => 'false',
        ]);
    }

    private function php(array $args, ?array &$out = null, int $timeout = 120): int
    {
        $cmd = array_merge([PHP_BINARY, '-d', 'xdebug.mode=off'], $args);
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2), $this->env());
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $code = proc_close($p);
        $out = ['stdout' => $stdout, 'stderr' => $stderr];

        return $code;
    }

    public function test_many_processes_write_at_the_same_time_without_error_or_loss(): void
    {
        $root = dirname(__DIR__, 2);
        $worker = $root.'/tests/Support/concurrency_worker.php';

        // Schéma + données de départ
        $this->assertSame(0, $this->php([$root.'/artisan', 'migrate', '--force', '--no-interaction'], $o), 'migrate: '.json_encode($o));
        $this->assertSame(0, $this->php([$worker, 'prepare', (string) self::WORKERS], $o), 'prepare: '.json_encode($o));
        $ids = json_decode($o['stdout'], true);
        $this->assertCount(self::WORKERS, $ids);

        // Les processus démarrent TOUS à la même seconde
        $startAt = microtime(true) + 4;
        $procs = [];
        foreach ($ids as $id) {
            $procs[$id] = proc_open(
                [PHP_BINARY, '-d', 'xdebug.mode=off', $worker, 'work', (string) $id, (string) $startAt, (string) self::ROUNDS],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $this->env()
            );
            $procs[$id] = [$procs[$id], $pipes];
        }

        $errors = [];
        $started = 0;
        foreach ($procs as $id => [$p, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            proc_close($p);
            $res = json_decode($stdout, true);
            $this->assertIsArray($res, "Le processus de l'attempt {$id} n'a pas rendu de résultat : {$stderr} {$stdout}");
            $errors = array_merge($errors, $res['errors']);
            $started += $res['started'];
        }

        $this->assertSame([], $errors, 'Erreurs d\'écriture simultanée : '.implode(' | ', array_slice($errors, 0, 3)));

        // Vérification directe dans la base : rien de perdu, base saine
        $pdo = new PDO('sqlite:'.$this->db);
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame(self::WORKERS + $started, (int) $pdo->query('select count(*) from attempts')->fetchColumn(), 'Une tentative a été perdue.');
        $this->assertSame(self::WORKERS * (self::ROUNDS / 5), $started);

        // Pour chaque participant : l'état final = celui du dernier tour (option n° ROUNDS % 4 sur les 5 premières questions)
        foreach ($ids as $id) {
            $rows = $pdo->query("select aq.option_order, qo.id as oid from attempt_questions aq
                join attempt_answers aa on aa.attempt_question_id = aq.id join question_options qo on qo.id = aa.question_option_id
                where aq.attempt_id = {$id} order by aq.position")->fetchAll(PDO::FETCH_ASSOC);
            $this->assertCount(5, $rows, "Tentative {$id} : 5 réponses attendues, une réponse est perdue ou dupliquée.");
            foreach ($rows as $row) {
                $order = json_decode($row['option_order'], true);
                $this->assertSame($order[self::ROUNDS % 4], (int) $row['oid'], "Tentative {$id} : la dernière écriture n'a pas gagné.");
            }
        }
    }
}