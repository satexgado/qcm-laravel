<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Setting;
use App\Services\AttemptReport;
use App\Services\AttemptService;

/** Résultat détaillé affiché au candidat (sans PDF) et réglage de ce qu'il voit après le test. */
class ResultReviewTest extends QcmTestCase
{
    /**
     * Évaluation « normale » terminée : réponses justes pour les questions « u » et « v », une question « m » à moitié juste
     * (1 bonne réponse sur 2), les autres sans réponse.
     */
    private function finished(string $type = 'normale'): Attempt
    {
        $this->configureType(TestType::from($type), 32, 60, 60);   // toute la banque de test
        $type === 'entrainement' ? $this->startTraining() : $this->startAttempt('Diallo', 'Fatou', $type);
        $a = Attempt::latest('id')->firstOrFail();
        $halfDone = false;
        foreach ($a->items()->with('question.options')->orderBy('position')->get() as $it) {
            $opts = $it->question->options->sortBy('position')->values();
            if ($it->question->type === 'm') {
                if (! $halfDone) {
                    AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $opts[0]->id]);
                    $halfDone = true;
                }
            } else {
                AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $opts[0]->id]);
            }
        }

        return app(AttemptService::class)->submit($a, 'manuel');
    }

    public function test_default_is_the_full_correction_for_every_type(): void
    {
        foreach (TestType::cases() as $t) {
            $this->assertSame('full', $t->review());
        }
    }

    public function test_full_review_shows_themes_and_every_question_with_corrections(): void
    {
        $a = $this->finished();
        $res = $this->get(route('attempt.result', $a->token))->assertOk();

        $res->assertSee('Résultats par thème')->assertSee('Détail de vos réponses')->assertSee('Seulement mes erreurs')->assertSee('Tout déplier');
        $res->assertSee('Partiel · 0,5 pt');                      // la question « m » à moitié juste
        $res->assertSee('Sans réponse');
        $res->assertSee('Télécharger mon résultat (PDF)');         // le PDF reste une option

        $items = AttemptReport::items($a);
        $this->assertCount(32, $items);
        $first = $items->first();
        $res->assertSee($first['text'])->assertSee($first['explanation']);

        // Le nombre d'erreurs du filtre = questions pas entièrement justes
        $wrong = $items->filter(fn ($i) => $i['state'] !== 'full')->count();
        $res->assertSee("Seulement mes erreurs ($wrong)", false);

        // Une question fausse montre la bonne réponse
        $bad = $items->first(fn ($i) => $i['state'] === 'none');
        $res->assertSee($bad['correct']);
    }

    public function test_theme_totals_add_up_to_the_score(): void
    {
        $a = $this->finished();
        $themes = AttemptReport::themes(AttemptReport::items($a));

        $this->assertCount(4, $themes);
        $this->assertEqualsWithDelta((float) $a->score, array_sum(array_column($themes, 'points')), 0.01);
        $this->assertSame(32, array_sum(array_column($themes, 'total')));
        $this->assertSame(array_column($themes, 'name'), ['Thème 0', 'Thème 1', 'Thème 2', 'Thème 3'], 'ordre des thèmes de la banque');
    }

    public function test_themes_only_mode_hides_questions_and_corrections_server_side(): void
    {
        Setting::set(TestType::Normale->settingKey('review'), 'themes');
        $a = $this->finished();
        $items = AttemptReport::items($a);

        $res = $this->get(route('attempt.result', $a->token))->assertOk();
        $res->assertSee('Résultats par thème')->assertDontSee('Détail de vos réponses')->assertSee('Télécharger mon résultat (PDF)');
        $html = $res->getContent();
        $this->assertStringNotContainsString($items->first()['text'], $html);
        $this->assertStringNotContainsString($items->first()['explanation'], $html);
    }

    public function test_score_only_mode_sends_nothing_else(): void
    {
        Setting::set(TestType::Normale->settingKey('review'), 'score');
        $a = $this->finished();
        $items = AttemptReport::items($a);

        $res = $this->get(route('attempt.result', $a->token))->assertOk();
        $res->assertDontSee('Résultats par thème')->assertDontSee('Détail de vos réponses');
        $html = $res->getContent();
        foreach ($items->take(5) as $i) {
            $this->assertStringNotContainsString($i['text'], $html);
            $this->assertStringNotContainsString($i['explanation'], $html);
        }
        $this->assertStringContainsString('ADMIS', strtoupper($html) );
    }

    public function test_each_test_type_has_its_own_setting(): void
    {
        Setting::set(TestType::Normale->settingKey('review'), 'score');
        $evaluation = $this->finished('normale');
        $training = $this->finished('entrainement');

        $this->get(route('attempt.result', $evaluation->token))->assertDontSee('Détail de vos réponses');
        $this->get(route('attempt.result', $training->token))->assertSee('Détail de vos réponses');   // entraînement : correction complète
    }

    public function test_the_candidate_pdf_follows_the_setting_and_the_trainer_pdf_stays_full(): void
    {
        $a = $this->finished();
        $items = AttemptReport::items($a);
        $themes = AttemptReport::themes($items);
        $render = fn (string $mode) => view('pdf.result', [
            'attempt' => $a->load('participant'), 'review' => $mode, 'items' => $mode === 'full' ? $items : collect(),
            'themes' => $mode === 'score' ? [] : $themes, 'title' => 'T', 'logo' => null,
        ])->render();

        $full = $render('full');
        $this->assertStringContainsString('Détail des réponses', $full);
        $this->assertStringContainsString('Résultats par thème', $full);
        $this->assertStringContainsString(e($items->first()['text']), $full);

        $themesOnly = $render('themes');
        $this->assertStringContainsString('Résultats par thème', $themesOnly);
        $this->assertStringNotContainsString('Détail des réponses', $themesOnly);

        $score = $render('score');
        $this->assertStringNotContainsString('Résultats par thème', $score);
        $this->assertStringNotContainsString('Détail des réponses', $score);

        // Les routes répondent : candidat (réglage du type) et formateur (toujours complet)
        $this->get(route('attempt.pdf', $a->token))->assertOk();
        $this->actingAs($this->admin());
        $this->get(route('admin.results.pdf', $a))->assertOk();
    }

    public function test_settings_screen_saves_and_validates_the_review_mode(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/settings')->assertOk()->assertSee('Après le test, le candidat voit')->assertSee('Correction complète');

        $payload = fn (array $review) => ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50, 'review' => $review['entrainement'] ?? 'full'],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60, 'review' => $review['normale'] ?? 'full'],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70, 'review' => $review['approfondie'] ?? 'full'],
        ]];

        $this->post('/admin/settings', $payload(['normale' => 'tout']))->assertSessionHasErrors('types.normale.review');
        $this->post('/admin/settings', $payload(['normale' => 'score', 'approfondie' => 'themes']))->assertSessionHasNoErrors();
        $this->assertSame('score', TestType::Normale->review());
        $this->assertSame('themes', TestType::Approfondie->review());
        $this->assertSame('full', TestType::Entrainement->review());
    }

    public function test_an_open_attempt_still_redirects_and_unknown_tokens_are_404(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->get(route('attempt.result', $a->token))->assertRedirect(route('attempt.show', $a->token));
        $this->get('/attempt/01ZZZZZZZZZZZZZZZZZZZZZZZZ/result')->assertNotFound();
    }
}
