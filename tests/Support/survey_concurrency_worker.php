<?php

/**
 * Processus de travail du test d'écritures simultanées du module Sondages (lancé par tests/Feature/SurveyConcurrencyTest.php).
 *   php survey_concurrency_worker.php prepare <nbParticipants>
 *   php survey_concurrency_worker.php work <idParticipant> <heureDeDépart(s)> <tours>
 *   php survey_concurrency_worker.php host <heureDeDépart(s)> <actions>
 * La base visée est donnée par DB_DATABASE (fichier SQLite réel partagé entre les processus).
 */

use App\Models\QaQuestion;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Services\QaService;
use App\Services\SurveyAnswers;
use App\Services\SurveyException;
use App\Services\SurveyHost;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Même garde-fou que concurrency_worker.php : ne jamais écrire dans la vraie base.
$target = getenv('DB_DATABASE');
if ($app->configurationIsCached() || ! $target || realpath((string) config('database.connections.sqlite.database')) !== realpath($target)) {
    fwrite(STDERR, "REFUS : la base visée n'est pas celle du test (configuration en cache ?). Arrêtez le QCM avant les tests.\n");
    exit(2);
}

$mode = $argv[1] ?? '';

if ($mode === 'prepare') {
    $n = (int) $argv[2];
    $s = Survey::create(['title' => 'Charge', 'mode' => Survey::MODE_DIRECT, 'status' => Survey::OPEN, 'opened_at' => now(), 'qa_enabled' => true]);
    foreach ([0, 1] as $pos) {
        $it = SurveyItem::create(['survey_id' => $s->id, 'position' => $pos, 'type' => SurveyItem::SINGLE, 'text' => "Q$pos"]);
        foreach (['A', 'B', 'C', 'D'] as $k => $l) {
            $it->options()->create(['position' => $k, 'label' => $l]);
        }
    }
    $s->update(['current_item_id' => $s->items()->first()->id]);
    $s->items()->first()->update(['status' => SurveyItem::OPEN]);
    $qa = QaQuestion::create(['survey_id' => $s->id, 'text' => 'Une question du public ?']);
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $ids[] = SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => hash('sha256', "w$i")])->id;
    }
    echo json_encode(['survey' => $s->id, 'qa' => $qa->id, 'people' => $ids]);
    exit(0);
}

if ($mode === 'work') {
    [$rid, $startAt, $rounds] = [(int) $argv[2], (float) $argv[3], (int) $argv[4]];
    $answers = app(SurveyAnswers::class);
    $qa = app(QaService::class);
    $r = SurveyRespondent::findOrFail($rid);
    $survey = Survey::findOrFail($r->survey_id);
    $item = $survey->items()->with('options')->orderBy('position')->first();
    $q = QaQuestion::where('survey_id', $survey->id)->first();
    while (microtime(true) < $startAt) {
        usleep(1000);
    }
    $errors = [];
    $refused = 0;
    for ($i = 1; $i <= $rounds; $i++) {
        try {
            $answers->answer($survey->refresh(), $r, $item->id, ['options' => [$item->options[$i % 4]->id]]);   // dernier tour = état final attendu
            $qa->vote($survey, $r, $q, $i % 2 === 1);                                                          // vote, retrait, vote… : impair = voté
        } catch (SurveyException $e) {
            $refused++;   // refus métier normal (question fermée par l'animateur pendant la rafale)
        } catch (Throwable $e) {
            $errors[] = get_class($e).': '.substr($e->getMessage(), 0, 160);
        }
    }
    echo json_encode(['errors' => $errors, 'refused' => $refused]);
    exit(0);
}

if ($mode === 'host') {
    // L'animateur agit pendant la rafale : ferme et rouvre la question, affiche les résultats (chaque action écrit state_rev).
    [$startAt, $actions] = [(float) $argv[2], (int) $argv[3]];
    $host = app(SurveyHost::class);
    $survey = Survey::firstOrFail();
    $item = $survey->items()->orderBy('position')->first();
    while (microtime(true) < $startAt) {
        usleep(1000);
    }
    $errors = [];
    for ($i = 0; $i < $actions; $i++) {
        try {
            $host->openItem($survey->refresh(), $item);
            $host->showResults($survey->refresh(), true);
            usleep(3000);
        } catch (Throwable $e) {
            $errors[] = get_class($e).': '.substr($e->getMessage(), 0, 160);
        }
    }
    echo json_encode(['errors' => $errors]);
    exit(0);
}

if ($mode === 'verify') {
    $q = fn (string $sql) => (int) Illuminate\Support\Facades\DB::selectOne($sql)->n;
    echo json_encode([
        'integrity' => Illuminate\Support\Facades\DB::selectOne('PRAGMA integrity_check')->integrity_check,
        'responses' => $q('select count(*) n from survey_responses'),
        'values' => $q('select count(*) n from survey_response_values'),
        'orphans' => $q('select count(*) n from survey_response_values v left join survey_responses r on r.id = v.response_id where r.id is null'),
        'votes' => $q('select count(*) n from qa_votes'),
        'votes_count' => $q('select votes_count n from qa_questions'),
        'dup_votes' => $q('select count(*) n from (select 1 from qa_votes group by qa_question_id, respondent_id having count(*) > 1)'),
        'rev' => $q('select state_rev n from surveys'),
    ]);
    exit(0);
}

fwrite(STDERR, "mode inconnu\n");
exit(2);
