<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Setting;
use App\Services\AttemptService;
use Cache;
use Database\Seeders\DatabaseSeeder;

class TestTypesTest extends QcmTestCase
{
    private function clearTypeSettings(): void
    {
        Setting::query()->where('key', 'like', 'type.%')->delete();
        Cache::forget('qcm.settings');
    }

    private function finish(Attempt $a): Attempt
    {
        return app(AttemptService::class)->submit($a, 'manuel');
    }

    private function finishedEvaluation(string $type, string $nom, string $prenom): Attempt
    {
        $this->startAttempt($nom, $prenom, $type);

        return $this->finish(Attempt::where('type', $type)->latest('id')->firstOrFail());
    }

    public function test_default_parameters_of_the_three_types(): void
    {
        $this->clearTypeSettings();

        $this->assertSame([20, 20], [TestType::Entrainement->questions(), TestType::Entrainement->durationMin()]);
        $this->assertSame([30, 35], [TestType::Normale->questions(), TestType::Normale->durationMin()]);
        $this->assertSame([40, 45], [TestType::Approfondie->questions(), TestType::Approfondie->durationMin()]);
        $this->assertSame(60, TestType::Normale->threshold());

        // L'accueil propose le code (évaluation) et l'entraînement libre, avec ses paramètres.
        $this->get('/')->assertOk()
            ->assertSee('Passer mon évaluation')->assertSee('Code personnel')
            ->assertSee('Commencer', false)->assertSee('entraîner', false)->assertSee('20 questions')->assertSee('20 min');
    }

    public function test_seeder_sets_each_type_without_overwriting_trainer_choice(): void
    {
        $this->clearTypeSettings();
        (new DatabaseSeeder)->run();
        $this->assertSame('45', Setting::query()->find('type.approfondie.duration')->value);
        $this->assertSame('20', Setting::query()->find('type.entrainement.questions')->value);

        Setting::set('type.normale.questions', 12);
        (new DatabaseSeeder)->run();
        $this->assertSame(12, TestType::Normale->questions());
    }

    public function test_each_type_creates_attempt_with_its_own_questions_and_duration(): void
    {
        $this->configureType(TestType::Entrainement, 5, 20, 50);
        $this->configureType(TestType::Normale, 8, 35, 60);
        $this->configureType(TestType::Approfondie, 12, 45, 70);

        $this->startTraining()->assertRedirect();
        $this->startAttempt('Sidibé', 'Adama', 'normale');
        $this->startAttempt('Diallo', 'Fatou', 'approfondie');

        foreach ([['entrainement', 5, 20], ['normale', 8, 35], ['approfondie', 12, 45]] as [$type, $n, $min]) {
            $a = Attempt::where('type', $type)->firstOrFail();
            $this->assertSame($n, $a->items()->count(), $type);
            $this->assertSame($min, $a->limit_min, $type);
            $this->assertSame($min * 60, (int) $a->started_at->diffInSeconds($a->deadline_at, true), $type);
        }
    }

    public function test_training_is_anonymous_unlimited_and_needs_no_code(): void
    {
        $this->startTraining()->assertRedirect();
        $a = Attempt::firstOrFail();
        $this->assertNull($a->participant_id);
        $this->assertNull($a->invitation_id);
        $this->assertSame(TestType::Entrainement, $a->type);
        $this->assertSame('Anonyme', $a->holderName());

        $this->finish($a);
        $this->startTraining()->assertRedirect(); // jamais bloqué
        $this->assertSame(2, Attempt::where('type', 'entrainement')->count());
        $this->assertSame(0, \App\Models\Participant::count());
    }

    public function test_training_result_and_pdf_work_for_anonymous_users(): void
    {
        $this->startTraining();
        $a = $this->finish(Attempt::firstOrFail());

        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee('Entraînement rapide')->assertSee('Merci !');
        $pdf = $this->get(route('attempt.pdf', $a->token))->assertOk();
        $this->assertStringContainsString('ANONYME', $pdf->headers->get('content-disposition'));
    }

    public function test_home_offers_to_resume_the_open_attempt_of_the_session(): void
    {
        $this->get('/')->assertDontSee('Reprendre mon test');
        $this->startTraining();
        $a = Attempt::firstOrFail();
        $this->get('/')->assertOk()->assertSee('Reprendre mon test')->assertSee(route('attempt.show', $a->token));

        $this->finish($a);
        $this->get('/')->assertDontSee('Reprendre mon test');
    }

    public function test_training_start_is_rate_limited_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->startTraining()->assertRedirect();
        }
        $this->startTraining()->assertSessionHasErrors('training');
        $this->assertSame(30, Attempt::count());
    }

    public function test_evaluation_code_decides_the_type(): void
    {
        $this->configureType(TestType::Normale, 8, 35, 60);
        $this->configureType(TestType::Approfondie, 12, 45, 70);

        $this->startEvaluation($this->invite('A', 'Un', 'approfondie')->code);
        $a = Attempt::firstOrFail();
        $this->assertSame([TestType::Approfondie, 12, 45], [$a->type, $a->items()->count(), $a->limit_min]);

        $this->flushSession();
        $this->startEvaluation($this->invite('B', 'Deux', 'normale')->code);
        $b = Attempt::latest('id')->first();
        $this->assertSame([TestType::Normale, 8, 35], [$b->type, $b->items()->count(), $b->limit_min]);
    }

    public function test_old_global_access_code_flow_no_longer_exists(): void
    {
        $this->post('/start', ['type' => 'normale', 'nom' => 'A', 'prenom' => 'B', 'code' => 'x'])->assertNotFound();
        $this->assertNull(Setting::get('access_code'));
    }

    public function test_threshold_is_per_type_and_snapshotted(): void
    {
        $this->configureType(TestType::Entrainement, 10, 20, 50);
        $this->configureType(TestType::Normale, 10, 35, 90);

        $this->startTraining();
        $this->startAttempt('Sidibé', 'Adama', 'normale');
        foreach (['entrainement', 'normale'] as $type) {
            $a = Attempt::where('type', $type)->firstOrFail();
            foreach ($a->items()->with('question.options')->take(7)->get() as $it) { // 7/10 = 70 %
                app(AttemptService::class)->answer($a, $it->question_id, $it->question->options->where('is_correct', true)->pluck('id')->all());
            }
            $this->finish($a);
        }

        $t = Attempt::where('type', 'entrainement')->firstOrFail();
        $n = Attempt::where('type', 'normale')->firstOrFail();
        $this->assertSame([70, 50, true], [$t->pct, $t->threshold, $t->admis]);
        $this->assertSame([70, 90, false], [$n->pct, $n->threshold, $n->admis]);
    }

    public function test_evaluation_result_page_and_pdf_show_the_type_and_name(): void
    {
        $a = $this->finishedEvaluation('approfondie', 'Sidibé', 'Adama');
        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee('Évaluation approfondie')->assertSee('Merci, Adama !');
        $pdf = $this->get(route('attempt.pdf', $a->token))->assertOk();
        $this->assertStringContainsString('SIDIBE_ADAMA', $pdf->headers->get('content-disposition'));
    }

    public function test_admin_results_hide_training_by_default_and_filter_by_type(): void
    {
        $this->actingAs($this->admin());
        $this->startTraining();
        $this->finish(Attempt::firstOrFail());
        $this->finishedEvaluation('normale', 'Normal', 'Person');
        $this->finishedEvaluation('approfondie', 'Deep', 'Person');

        $this->get('/admin/results')->assertOk()->assertSee('NORMAL')->assertSee('DEEP')->assertDontSee('Anonyme');
        $this->get('/admin/results?type=entrainement')->assertOk()->assertSee('Anonyme')->assertDontSee('NORMAL');
        $this->get('/admin/results?type=tous')->assertOk()->assertSee('Anonyme')->assertSee('NORMAL')->assertSee('DEEP');
        $this->get('/admin/results?type=approfondie')->assertOk()->assertSee('DEEP')->assertDontSee('NORMAL');
        $this->get('/admin/results?type=garbage')->assertOk()->assertDontSee('Anonyme'); // retombe sur le défaut
        $this->get('/admin/results?type=tous&q=normal')->assertOk()->assertSee('NORMAL')->assertDontSee('DEEP')->assertDontSee('Anonyme');
    }

    public function test_stats_detail_and_export_handle_anonymous_attempts(): void
    {
        $this->actingAs($this->admin());
        $this->startTraining();
        $a = $this->finish(Attempt::firstOrFail());
        $this->finishedEvaluation('normale', 'Normal', 'Person');

        $this->get('/admin/stats')->assertOk();
        $this->get('/admin/stats?type=entrainement')->assertOk()->assertSee('En vert');
        $this->get('/admin/stats?type=tous')->assertOk()->assertDontSee('En vert');
        $this->get("/admin/results/{$a->id}")->assertOk()->assertSee('Anonyme')->assertDontSee('Nouvelle convocation');
        $this->get("/admin/results/{$a->id}/pdf")->assertOk();

        $default = $this->get('/admin/export.xlsx')->assertOk();
        $this->assertStringContainsString('evaluations', $default->headers->get('content-disposition'));
        $this->get('/admin/export.xlsx?type=tous')->assertOk(); // inclut l'anonyme sans erreur
        $train = $this->get('/admin/export.xlsx?type=entrainement')->assertOk();
        $this->assertStringContainsString('entrainement', $train->headers->get('content-disposition'));
    }

    public function test_settings_are_per_type_and_validated(): void
    {
        $this->actingAs($this->admin());
        $ok = fn (array $over = []) => ['title' => 'Mon QCM', 'types' => array_replace_recursive([
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ], $over)];

        $this->post('/admin/settings', $ok(['approfondie' => ['questions' => 33]]))->assertSessionHasErrors('types.approfondie.questions'); // > 32 actives
        $this->post('/admin/settings', $ok(['normale' => ['questions' => 0]]))->assertSessionHasErrors('types.normale.questions');
        $this->post('/admin/settings', $ok(['entrainement' => ['duration' => 0]]))->assertSessionHasErrors('types.entrainement.duration');
        $this->post('/admin/settings', $ok(['normale' => ['duration' => 301]]))->assertSessionHasErrors('types.normale.duration');
        $this->post('/admin/settings', $ok(['approfondie' => ['threshold' => 101]]))->assertSessionHasErrors('types.approfondie.threshold');

        $this->post('/admin/settings', $ok())->assertSessionHasNoErrors();
        $this->assertSame([10, 15, 50], [TestType::Entrainement->questions(), TestType::Entrainement->durationMin(), TestType::Entrainement->threshold()]);
        $this->assertSame([20, 30, 60], [TestType::Normale->questions(), TestType::Normale->durationMin(), TestType::Normale->threshold()]);
        $this->assertSame([30, 40, 70], [TestType::Approfondie->questions(), TestType::Approfondie->durationMin(), TestType::Approfondie->threshold()]);

        $page = $this->get('/admin/settings')->assertOk();
        $page->assertSee('Évaluation approfondie')->assertDontSee("Code d'accès des candidats");
    }

    public function test_bank_warning_uses_the_largest_type(): void
    {
        $this->actingAs($this->admin());
        $this->configureType(TestType::Approfondie, 40, 45, 60); // plus que les 32 questions actives
        $this->get('/admin/bank')->assertOk()->assertSee('moins de 40 questions actives');
    }
}
