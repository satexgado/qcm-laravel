<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\Setting;
use App\Models\Theme;
use App\Services\AttemptService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Base de test sur un VRAI fichier SQLite (pas en mémoire) : nécessaire pour VACUUM INTO, ATTACH, le mode WAL
 * et les processus parallèles. Le dossier de sauvegardes est aussi temporaire.
 */
abstract class FileDbTestCase extends TestCase
{
    protected string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcm-fdb-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        touch($this->tmp.DIRECTORY_SEPARATOR.'db.sqlite');

        config(['database.connections.filedb' => array_merge(config('database.connections.sqlite'), ['database' => $this->tmp.DIRECTORY_SEPARATOR.'db.sqlite'])]);
        config(['database.default' => 'filedb', 'qcm.backup_dir' => $this->tmp.DIRECTORY_SEPARATOR.'backups']);
        DB::purge('filedb');
        Cache::flush();
        Storage::fake('public');
        Artisan::call('migrate', ['--force' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('filedb');
        DB::purge('filedb');
        $this->rrmdir($this->tmp);
        parent::tearDown();
    }

    protected function rrmdir(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (in_array(basename($f), ['.', '..'], true)) {
                continue;
            }
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }

    protected function dbFile(): string
    {
        return $this->tmp.DIRECTORY_SEPARATOR.'db.sqlite';
    }

    /** Petite banque de questions (30 questions à 4 options, la première est juste). */
    protected function makeBank(): void
    {
        $theme = Theme::create(['name' => 'T', 'position' => 0]);
        for ($i = 1; $i <= 30; $i++) {
            $q = Question::create(['code' => 'Q'.$i, 'theme_id' => $theme->id, 'type' => 'u', 'text' => "Q$i", 'explanation' => 'e', 'source' => 's']);
            foreach (['A', 'B', 'C', 'D'] as $p => $l) {
                $q->options()->create(['position' => $p, 'label' => $l, 'is_correct' => $p === 0]);
            }
        }
        Setting::set(TestType::Entrainement->settingKey('questions'), 20);
    }

    /** Une tentative d'entraînement avec quelques réponses. */
    protected function makeAttemptWithAnswers(int $answers = 5): Attempt
    {
        $svc = app(AttemptService::class);
        $a = $svc->start(null, TestType::Entrainement);
        foreach ($a->items()->with('question.options')->take($answers)->get() as $it) {
            $svc->answer($a, $it->question_id, [$it->option_order[0]]);
        }

        return $a;
    }

    /** Contenu des tables métier, pour comparer l'état avant/après. @return array<string, array> */
    protected function snapshotTables(): array
    {
        $out = [];
        foreach (['themes', 'questions', 'question_options', 'participants', 'invitations', 'attempts', 'attempt_questions', 'attempt_answers', 'settings', 'users'] as $t) {
            $rows = DB::table($t)->orderBy(DB::raw('1'))->get()->map(fn ($r) => (array) $r)->all();
            if ($t === 'settings') {   // les réglages de suivi des sauvegardes changent à chaque sauvegarde : hors comparaison
                $rows = array_values(array_filter($rows, fn ($r) => ! str_starts_with($r['key'], 'backup.')));
            }
            $out[$t] = $rows;
        }

        return $out;
    }
}