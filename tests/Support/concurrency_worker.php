<?php

/**
 * Processus de travail du test d'écritures simultanées (lancé par tests/Feature/ConcurrentWritesTest.php).
 *   php concurrency_worker.php prepare <nbTentatives>
 *   php concurrency_worker.php work <idTentative> <heureDeDépart(s)> <tours>
 * La base visée est donnée par la variable d'environnement DB_DATABASE (fichier SQLite réel, partagé entre les processus).
 */

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\Setting;
use App\Models\Theme;
use App\Services\AttemptService;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Garde-fou : ce script CRÉE des questions, un thème et des tentatives. Si la configuration est en cache (serveur QCM lancé),
// Laravel ignore DB_DATABASE et il écrirait dans la VRAIE base : on refuse, sauf si la base visée est bien celle demandée.
$target = getenv('DB_DATABASE');
if ($app->configurationIsCached() || ! $target || realpath((string) config('database.connections.sqlite.database')) !== realpath($target)) {
    fwrite(STDERR, "REFUS : la base visée n'est pas celle du test (configuration en cache ?). Arrêtez le QCM (Arreter le QCM.bat) avant les tests.\n");
    exit(2);
}

$mode = $argv[1] ?? '';

if ($mode === 'prepare') {
    $n = (int) $argv[2];
    $theme = Theme::create(['name' => 'T', 'position' => 0]);
    for ($i = 1; $i <= 30; $i++) {
        $q = Question::create(['code' => 'Q'.$i, 'theme_id' => $theme->id, 'type' => 'u', 'text' => "Q$i", 'explanation' => 'e', 'source' => 's']);
        foreach (['A', 'B', 'C', 'D'] as $p => $l) {
            $q->options()->create(['position' => $p, 'label' => $l, 'is_correct' => $p === 0]);
        }
    }
    Setting::set(TestType::Entrainement->settingKey('questions'), 20);
    $svc = app(AttemptService::class);
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $ids[] = $svc->start(null, TestType::Entrainement)->id;
    }
    echo json_encode($ids);
    exit(0);
}

if ($mode === 'writer') {
    // Écrit en continu (nouvelle tentative = 1 transaction avec 20 lignes liées) jusqu'à l'heure donnée.
    $until = (float) $argv[2];
    $svc = app(AttemptService::class);
    $n = 0;
    while (microtime(true) < $until) {
        $svc->start(null, TestType::Entrainement);
        $n++;
        usleep(2000);
    }
    echo json_encode(['written' => $n]);
    exit(0);
}

if ($mode === 'work') {
    [$attemptId, $startAt, $rounds] = [(int) $argv[2], (float) $argv[3], (int) $argv[4]];
    $svc = app(AttemptService::class);
    $attempt = Attempt::findOrFail($attemptId);
    $items = $attempt->items()->with('question')->get();

    while (microtime(true) < $startAt) {
        usleep(1000);   // tous les processus démarrent ensemble
    }

    $errors = [];
    $started = 0;
    for ($r = 1; $r <= $rounds; $r++) {
        try {
            $ops = [];
            foreach ($items->take(5) as $k => $it) {
                // Chaque tour réécrit 5 questions ; le dernier tour fixe l'état final attendu (option n° r % 4).
                $ops[] = ['q' => $it->question_id, 'opts' => [$it->option_order[$r % 4]], 'ts' => (int) (microtime(true) * 1000) + $r];
            }
            $svc->sync($attempt, $ops, $r % 20);
            if ($r % 5 === 0) {   // en plus : une grosse transaction concurrente (démarrage d'une nouvelle tentative)
                $svc->start(null, TestType::Entrainement);
                $started++;
            }
        } catch (Throwable $e) {
            $errors[] = get_class($e).': '.substr($e->getMessage(), 0, 160);
        }
    }
    echo json_encode(['errors' => $errors, 'started' => $started]);
    exit(0);
}

fwrite(STDERR, "mode inconnu\n");
exit(2);