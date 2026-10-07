<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Participant;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttemptService;
use Cache;
use Database\Seeders\DatabaseSeeder;

class TestTypesTest extends QcmTestCase
{
    private function finish(string $type = 'normale', string $nom = 'Sidibé', string $prenom = 'Adama'): Attempt
    {
        $this->startAttempt($nom, $prenom, $type);
        $a = Attempt::where('type', $type)->latest('id')->firstOrFail();

        return app(AttemptService::class)->submit($a, 'manuel');
    }

    private function admin(): User
    {
        return User::factory()->create();
    }

    private function clearTypeSettings(): void
    {
        Setting::query()->where('key', 'like', 'type.%')->delete();
        Cache::forget('qcm.settings');
    }

    public function test_default_parameters_of_the_three_types(): void
    {
        $this->clearTypeSettings();

        $this->assertSame([20, 20], [TestType::Entrainement->questions(), TestType::Entrainement->durationMin()]);
        $this->assertSame([30, 35], [TestType::Normale->questions(), TestType::Normale->durationMin()]);
        $this->assertSame([40, 45], [TestType::Approfondie->questions(), TestType::Approfondie->durationMin()]);
        $this->assertSame(60, TestType::Normale->threshold());

        $this->get('/')->assertOk()
            ->assertSee('Entraînement rapide')->assertSee('Évaluation normale')->assertSee('Évaluation approfondie')
            ->assertSee('20 questions')->assertSee('30 questions')->assertSee('40 questions')
            ->assertSee('45 min')->assertSee('35 min');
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

    public function test_type_is_required_and_validated(): void
    {
        $base = ['nom' => 'A', 'prenom' => 'B', 'code' => self::CODE];
        $this->post('/start', $base)->assertSessionHasErrors('type');
        $this->post('/start', $base + ['type' => 'nimporte'])->assertSessionHasErrors('type');
        $this->assertSame(0, Attempt::count());
    }

    public function test_each_type_creates_attempt_with_its_own_questions_and_duration(): void
    {
        $this->configureType(TestType::Entrainement, 5, 20, 50);
        $this->configureType(TestType::Normale, 8, 35, 60);
        $this->configureType(TestType::Approfondie, 12, 45, 70);

        foreach ([['entrainement', 5, 20], ['normale', 8, 35], ['approfondie', 12, 45]] as [$type, $n, $min]) {
            $this->startAttempt('Sidibé', 'Adama', $type);
            // une seule tentative ouverte à la fois : on clôt pour pouvoir lancer le type suivant
            $a = Attempt::where('type', $type)->firstOrFail();
            $this->assertSame($n, $a->items()->count(), $type);
            $this->assertSame($min, $a->limit_min, $type);
            $this->assertSame($min * 60, (int) $a->started_at->diffInSeconds($a->deadline_at, true), $type);
            app(AttemptService::class)->submit($a, 'manuel');
        }
    }

    public function test_training_can_be_repeated_without_authorization(): void
    {
        $this->finish('entrainement');
        $this->startAttempt('Sidibé', 'Adama', 'entrainement')->assertRedirect(); // pas bloqué
        $this->assertSame(2, Attempt::where('type', 'entrainement')->count());
        $this->assertSame(2, Attempt::where('type', 'entrainement')->latest('id')->first()->number);
    }

    public function test_evaluations_are_blocked_per_type(): void
    {
        $this->finish('normale');

        // même type : bloqué, avec le nom du type
        $this->startAttempt('Sidibé', 'Adama', 'normale')->assertOk()->assertSee('Accès bloqué')->assertSee('Évaluation normale');
        // autre type : autorisé
        $this->startAttempt('Sidibé', 'Adama', 'approfondie')->assertRedirect();
        // l'entraînement reste libre aussi
        app(AttemptService::class)->submit(Attempt::where('type', 'approfondie')->firstOrFail(), 'manuel');
        $this->startAttempt('Sidibé', 'Adama', 'entrainement')->assertRedirect();
    }

    public function test_retry_authorization_is_per_type_and_consumed_by_that_type_only(): void
    {
        $this->actingAs($this->admin());
        $this->finish('normale');
        $this->finish('approfondie');
        $p = Participant::firstOrFail();

        $this->post("/admin/participants/{$p->id}/authorize", ['type' => 'approfondie'])->assertRedirect();
        $this->assertTrue($p->hasRetryAuthorization(TestType::Approfondie));
        $this->assertFalse($p->hasRetryAuthorization(TestType::Normale));

        // la normale reste bloquée, l'approfondie est débloquée et l'autorisation consommée
        $this->startAttempt('Sidibé', 'Adama', 'normale')->assertSee('Accès bloqué');
        $this->startAttempt('Sidibé', 'Adama', 'approfondie')->assertRedirect();
        $this->assertFalse($p->fresh()->hasRetryAuthorization(TestType::Approfondie));
        $this->assertSame(2, Attempt::where('type', 'approfondie')->latest('id')->first()->number);
        $this->assertSame(1, Attempt::where('type', 'normale')->count());

        // pas d'autorisation pour l'entraînement ni pour un type inconnu
        $this->post("/admin/participants/{$p->id}/authorize", ['type' => 'entrainement'])->assertSessionHasErrors('type');
        $this->post("/admin/participants/{$p->id}/authorize", ['type' => 'zzz'])->assertSessionHasErrors('type');
        $this->post("/admin/participants/{$p->id}/authorize", [])->assertSessionHasErrors('type');
    }

    public function test_open_attempt_of_another_type_is_resumed(): void
    {
        $this->startAttempt('Sidibé', 'Adama', 'entrainement');
        $open = Attempt::firstOrFail();

        $this->startAttempt('Sidibé', 'Adama', 'approfondie')
            ->assertRedirect(route('attempt.show', $open->token))
            ->assertSessionHas('status');
        $this->assertSame(1, Attempt::count());
    }

    public function test_threshold_is_per_type_and_snapshotted(): void
    {
        $this->configureType(TestType::Entrainement, 10, 20, 50);
        $this->configureType(TestType::Normale, 10, 35, 90);

        foreach (['entrainement', 'normale'] as $type) {
            $this->startAttempt('Sidibé', 'Adama', $type);
            $a = Attempt::where('type', $type)->firstOrFail();
            foreach ($a->items()->with('question.options')->take(7)->get() as $it) { // 7/10 = 70 %
                app(AttemptService::class)->answer($a, $it->question_id, $it->question->options->where('is_correct', true)->pluck('id')->all());
            }
            app(AttemptService::class)->submit($a, 'manuel');
        }

        $t = Attempt::where('type', 'entrainement')->firstOrFail();
        $n = Attempt::where('type', 'normale')->firstOrFail();
        $this->assertSame([70, 50, true], [$t->pct, $t->threshold, $t->admis]);
        $this->assertSame([70, 90, false], [$n->pct, $n->threshold, $n->admis]);
    }

    public function test_result_page_and_pdf_show_the_type(): void
    {
        $a = $this->finish('approfondie');
        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee('Évaluation approfondie');
        $this->get(route('attempt.pdf', $a->token))->assertOk();
        $this->get(route('attempt.show', $a->token))->assertRedirect();
    }

    public function test_admin_results_hide_training_by_default_and_filter_by_type(): void
    {
        $this->actingAs($this->admin());
        $this->finish('entrainement', 'Train', 'Only');
        $this->finish('normale', 'Normal', 'Person');
        $this->finish('approfondie', 'Deep', 'Person');

        $this->get('/admin/results')->assertOk()->assertSee('NORMAL')->assertSee('DEEP')->assertDontSee('TRAIN');
        $this->get('/admin/results?type=entrainement')->assertOk()->assertSee('TRAIN')->assertDontSee('NORMAL');
        $this->get('/admin/results?type=tous')->assertOk()->assertSee('TRAIN')->assertSee('NORMAL')->assertSee('DEEP');
        $this->get('/admin/results?type=approfondie')->assertOk()->assertSee('DEEP')->assertDontSee('NORMAL');
        $this->get('/admin/results?type=garbage')->assertOk()->assertDontSee('TRAIN'); // retombe sur le défaut
    }

    public function test_stats_and_export_follow_the_type_filter(): void
    {
        $this->actingAs($this->admin());
        $this->finish('entrainement', 'Train', 'Only');
        $this->finish('normale', 'Normal', 'Person');

        $this->get('/admin/stats')->assertOk();
        $this->get('/admin/stats?type=entrainement')->assertOk()->assertSee('En vert');
        $this->get('/admin/stats?type=tous')->assertOk()->assertDontSee('En vert');

        $default = $this->get('/admin/export.xlsx')->assertOk();
        $this->assertStringContainsString('evaluations', $default->headers->get('content-disposition'));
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

        $this->post('/admin/settings', $ok() + ['access_code' => 'Nouveau-Code'])->assertSessionHasNoErrors();
        $this->assertSame([10, 15, 50], [TestType::Entrainement->questions(), TestType::Entrainement->durationMin(), TestType::Entrainement->threshold()]);
        $this->assertSame([20, 30, 60], [TestType::Normale->questions(), TestType::Normale->durationMin(), TestType::Normale->threshold()]);
        $this->assertSame([30, 40, 70], [TestType::Approfondie->questions(), TestType::Approfondie->durationMin(), TestType::Approfondie->threshold()]);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('nouveau-code', Setting::get('access_code')));

        // code vide = conserve l'actuel
        $this->post('/admin/settings', $ok())->assertSessionHasNoErrors();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('nouveau-code', Setting::get('access_code')));

        // et le tirage suit : une approfondie = 30 questions en 40 min
        $this->get('/admin/settings')->assertOk()->assertSee('Évaluation approfondie');
        $this->startAttempt('Sidibé', 'Adama', 'approfondie'); // code d'accès mis à jour → l'ancien est refusé
        $this->assertSame(0, Attempt::count());
    }

    public function test_settings_page_and_bank_warning_use_the_largest_type(): void
    {
        $this->actingAs($this->admin());
        $this->configureType(TestType::Approfondie, 40, 45, 60); // plus que les 32 questions actives
        $this->get('/admin/bank')->assertOk()->assertSee('moins de 40 questions actives');
        $this->get('/admin/settings')->assertOk();
    }
}
