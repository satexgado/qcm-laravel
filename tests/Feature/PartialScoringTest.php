<?php

namespace Tests\Feature;

use App\Exports\ResultsExport;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\AttemptQuestion;
use App\Services\AttemptService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Points partiels des questions à choix multiples : calcul, affichage, exports, recalcul des anciennes tentatives. */
class PartialScoringTest extends QcmTestCase
{
    private function openAttempt(): Attempt
    {
        // Toute la banque de test (32 questions) : nombre de questions « m » déterminé, tests reproductibles.
        $this->configureType(\App\Enums\TestType::Normale, 32, 60, 60);
        $this->startAttempt();

        return Attempt::firstOrFail();
    }

    /**
     * Banque de test : « u » et « v » : option 0 juste ; « m » : options 0 et 1 justes (4 options).
     * Enregistre les réponses : $mPlan = pour chaque question « m » (dans l'ordre), les positions d'options cochées.
     *
     * @param  array<int, array<int>>  $mPlan
     * @return array{attempt: Attempt, expected: float}
     */
    private function attemptWith(array $mPlan, bool $uvCorrect = true): array
    {
        $a = $this->openAttempt();
        $items = $a->items()->with('question.options')->orderBy('position')->get();
        $expected = 0.0;
        $mIndex = 0;
        foreach ($items as $it) {
            $opts = $it->question->options->sortBy('position')->values();
            if ($it->question->type === 'm') {
                $pick = $mPlan[$mIndex++] ?? [];
                foreach ($pick as $pos) {
                    AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $opts[$pos]->id]);
                }
                $good = count(array_intersect($pick, [0, 1]));
                $bad = count(array_diff($pick, [0, 1]));
                $expected += $pick ? max(0, ($good - $bad) / 2) : 0;
            } elseif ($uvCorrect) {
                AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $opts[0]->id]);
                $expected += 1;
            }
        }

        return ['attempt' => $a, 'expected' => $expected];
    }

    public function test_partial_points_are_summed_into_a_decimal_score(): void
    {
        // 1ʳᵉ « m » : 1 bonne = 0,5 ; 2ᵉ : 1 bonne + 1 mauvaise = 0 ; 3ᵉ : 2 bonnes = 1 ; 4ᵉ : tout coché = 0 ; 5ᵉ et 6ᵉ : rien = 0 ; total « m » = 1,5
        ['attempt' => $a, 'expected' => $expected] = $this->attemptWith([[0], [0, 2], [0, 1], [0, 1, 2, 3], [], []]);

        $a = app(AttemptService::class)->submit($a, 'manuel');

        $this->assertEquals($expected, $a->score);
        $this->assertNotEquals(floor($expected), $expected, 'le score doit comporter une partie décimale dans ce scénario');
        $this->assertSame((int) round($expected / $a->total * 100), $a->pct);
        $this->assertSame($a->pct >= $a->threshold, $a->admis);

        $pts = $a->items()->with('question')->orderBy('position')->get()->filter(fn ($i) => $i->question->type === 'm')->values()->map(fn ($i) => $i->points)->all();
        $this->assertEquals([0.5, 0.0, 1.0, 0.0, 0.0, 0.0], array_slice($pts, 0, 6));
    }

    public function test_is_correct_only_when_the_question_is_fully_right(): void
    {
        ['attempt' => $a] = $this->attemptWith([[0], [0, 1]]);
        $a = app(AttemptService::class)->submit($a, 'manuel');

        $m = $a->items()->with('question')->orderBy('position')->get()->filter(fn ($i) => $i->question->type === 'm')->values();
        $this->assertFalse($m[0]->is_correct);   // 0,5 pt : partiel, donc pas « correct »
        $this->assertEquals(0.5, $m[0]->points);
        $this->assertTrue($m[1]->is_correct);
        $this->assertEquals(1.0, $m[1]->points);
    }

    public function test_single_choice_and_true_false_are_unchanged(): void
    {
        ['attempt' => $a] = $this->attemptWith([], true);   // u/v tout juste, aucune réponse aux « m »
        $a = app(AttemptService::class)->submit($a, 'manuel');

        $uv = $a->items()->with('question')->get()->filter(fn ($i) => $i->question->type !== 'm');
        $this->assertGreaterThan(0, $uv->count());
        $this->assertTrue($uv->every(fn ($i) => $i->is_correct && (float) $i->points === 1.0));
        $this->assertEquals($uv->count(), $a->score);
    }

    public function test_result_page_detail_pdf_and_list_show_the_decimal_score(): void
    {
        ['attempt' => $a, 'expected' => $expected] = $this->attemptWith([[0], [0, 1]]);
        $a = app(AttemptService::class)->submit($a, 'manuel');
        $shown = rtrim(rtrim(number_format($expected, 2, ',', ''), '0'), ',').' / '.$a->total;

        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee($shown);
        $this->get(route('attempt.pdf', $a->token))->assertOk();

        $this->actingAs($this->admin());
        $this->get(route('admin.results.show', $a))->assertOk()->assertSee($shown)->assertSee('Partiel · 0,5 pt')->assertSee('Correct');
        $this->get('/admin/results?type=all')->assertOk()->assertSee($shown);
    }

    public function test_excel_export_has_points_and_a_partial_status(): void
    {
        ['attempt' => $a] = $this->attemptWith([[0], [0, 1]]);
        app(AttemptService::class)->submit($a, 'manuel');

        $sheets = (new ResultsExport(\App\Services\TypeFilter::ALL))->sheets();
        $detail = $sheets[1]->array();
        $this->assertSame('Points', end($detail[0]));
        $rows = array_slice($detail, 1);
        $this->assertContains('Partiel', array_column($rows, 12));
        $this->assertContains('Correct', array_column($rows, 12));
        $partial = collect($rows)->firstWhere(12, 'Partiel');
        $this->assertEquals(0.5, end($partial));

        $this->assertSame('Points obtenus', $sheets[2]->array()[0][6]);
    }

    public function test_stats_page_renders_with_partial_points(): void
    {
        ['attempt' => $a] = $this->attemptWith([[0]]);   // une « m » à 0,5 ; les autres sans réponse
        app(AttemptService::class)->submit($a, 'manuel');

        $this->actingAs($this->admin());
        $this->get('/admin/stats?type=all')->assertOk();
        $this->assertSame(1, DB::table('attempt_questions')->where('points', 0.5)->count());
    }

    public function test_rescore_dry_run_changes_nothing_apply_updates_and_is_idempotent(): void
    {
        ['attempt' => $a] = $this->attemptWith([[0], [0, 1]]);
        $a = app(AttemptService::class)->submit($a, 'manuel');

        // Simule une tentative notée avec l'ANCIENNE règle : tout ou rien, colonne points vide.
        $oldScore = $a->items()->where('is_correct', true)->count();
        AttemptQuestion::where('attempt_id', $a->id)->update(['points' => null]);
        $a->update(['score' => $oldScore, 'pct' => (int) round($oldScore / $a->total * 100), 'admis' => false]);
        $before = $a->fresh()->only(['score', 'pct', 'admis']);

        Artisan::call('qcm:rescore');   // simulation
        $this->assertStringContainsString('SIMULATION', Artisan::output());
        $this->assertEquals($before, $a->fresh()->only(['score', 'pct', 'admis']));
        $this->assertSame(0, AttemptQuestion::where('attempt_id', $a->id)->whereNotNull('points')->count());

        Artisan::call('qcm:rescore', ['--apply' => true]);
        $after = $a->fresh();
        $this->assertGreaterThan((float) $before['score'], (float) $after->score);   // le demi-point de la « m » partielle apparaît
        $this->assertSame(0, AttemptQuestion::where('attempt_id', $a->id)->whereNull('points')->count());

        Artisan::call('qcm:rescore', ['--apply' => true]);   // idempotent
        $this->assertStringContainsString('0 tentative(s) modifiée(s)', Artisan::output());
        $this->assertEquals($after->score, $a->fresh()->score);
    }

    public function test_rescore_ignores_open_attempts_and_uses_the_frozen_threshold(): void
    {
        $open = $this->openAttempt();                                       // reste en cours
        Artisan::call('qcm:rescore', ['--apply' => true]);
        $this->assertSame(Attempt::OPEN, $open->fresh()->status);
        $this->assertNull($open->fresh()->score);

        $this->startAttempt('Diallo', 'Fatou');
        $done = Attempt::where('id', '!=', $open->id)->firstOrFail();
        $items = $done->items()->with('question.options')->orderBy('position')->get();
        foreach ($items as $it) {   // toutes les questions justes
            foreach ($it->question->options->where('is_correct', true) as $o) {
                AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $o->id]);
            }
        }
        $done = app(AttemptService::class)->submit($done, 'manuel');
        $this->assertEquals($done->total, $done->score);

        // Seuil figé à 100 % (≠ réglage actuel) et ancien statut faux : le recalcul doit utiliser CE seuil.
        $done->update(['threshold' => 100, 'admis' => false, 'score' => 0, 'pct' => 0]);
        Artisan::call('qcm:rescore', ['--apply' => true]);
        $done->refresh();
        $this->assertSame(100, $done->pct);
        $this->assertTrue($done->admis);
        $this->assertSame(100, (int) $done->threshold, "le seuil figé n'est pas modifié");
    }
}
