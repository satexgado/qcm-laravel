<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Models\Participant;
use App\Models\QuestionOption;
use App\Services\AttemptService;
use Illuminate\Support\Facades\Artisan;

class ParticipantFlowTest extends QcmTestCase
{
    private function token(): string
    {
        return Attempt::firstOrFail()->token;
    }

    /** Répond à toutes les questions avec les bonnes options (via la base, pas via le client). */
    private function answerAll(Attempt $a, ?int $correctCount = null): void
    {
        $svc = app(AttemptService::class);
        foreach ($a->items()->with('question.options')->get() as $i => $it) {
            if ($correctCount !== null && $i >= $correctCount) {
                break;
            }
            $svc->answer($a, $it->question_id, $it->question->options->where('is_correct', true)->pluck('id')->all());
        }
    }

    public function test_wrong_access_code_is_refused(): void
    {
        $this->post('/start', ['nom' => 'A', 'prenom' => 'B', 'code' => 'nope'])->assertSessionHasErrors('code');
        $this->assertSame(0, Attempt::count());
    }

    public function test_access_code_is_case_insensitive_and_creates_20_questions(): void
    {
        $this->post('/start', ['nom' => 'Sidibé', 'prenom' => 'adama', 'code' => '  SECRET-CODE '])->assertRedirect();
        $a = Attempt::firstOrFail();
        $this->assertSame(20, $a->items()->count());
        $this->assertSame('SIDIBE', $a->participant->nom);
        $this->assertSame('Adama', $a->participant->prenom);
        $this->assertSame(60, $a->limit_min);
        // rotation entre thèmes : 20 questions / 4 thèmes → 5 par thème
        $perTheme = $a->items()->with('question')->get()->groupBy('question.theme_id')->map->count();
        $this->assertSame([5, 5, 5, 5], $perTheme->values()->all());
    }

    public function test_bruteforce_of_access_code_is_throttled(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->post('/start', ['nom' => 'A', 'prenom' => 'B', 'code' => 'bad'.$i]);
        }
        // même avec le bon code, l'IP est temporairement bloquée
        $this->post('/start', ['nom' => 'A', 'prenom' => 'B', 'code' => self::CODE])->assertSessionHasErrors('code');
        $this->assertSame(0, Attempt::count());
    }

    public function test_quiz_page_never_leaks_correct_answers(): void
    {
        $this->startAttempt();
        $html = $this->get(route('attempt.show', $this->token()))->assertOk()->getContent();
        $this->assertStringNotContainsString('is_correct', $html);
        $this->assertStringNotContainsString('Explication', $html); // les explications n'apparaissent qu'après coup
    }

    public function test_full_flow_scores_on_server_and_blocks_second_attempt(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->answerAll($a, 14); // 14 bonnes sur 20 = 70 %

        $this->postJson(route('attempt.submit', $a->token))->assertOk();
        $a->refresh();
        $this->assertTrue($a->isDone());
        $this->assertSame(14, $a->score);
        $this->assertSame(70, $a->pct);
        $this->assertTrue($a->admis);
        $this->assertSame('manuel', $a->submit_mode);

        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee('ADMIS');
        $this->get(route('attempt.show', $a->token))->assertRedirect(route('attempt.result', $a->token));

        // Deuxième essai : bloqué
        $this->startAttempt()->assertOk()->assertSee('Accès bloqué');
        $this->assertSame(1, Attempt::count());

        // Autorisation formateur → nouvelle tentative n° 2, autorisation consommée
        Participant::firstOrFail()->update(['retry_authorized' => true]);
        $this->startAttempt()->assertRedirect();
        $this->assertSame(2, Attempt::count());
        $this->assertSame(2, Attempt::latest('id')->first()->number);
        $this->assertFalse(Participant::firstOrFail()->retry_authorized);
    }

    public function test_resume_open_attempt_instead_of_creating_new_one(): void
    {
        $this->startAttempt();
        $this->startAttempt();
        $this->assertSame(1, Attempt::count());
    }

    public function test_answers_are_validated_and_stored_via_http(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $item = $a->items()->with('question.options')->first();
        $url = route('attempt.answers', $a->token);
        $opt = $item->option_order[0];

        $this->putJson($url, ['question_id' => $item->question_id, 'option_ids' => [$opt]])->assertOk();
        $this->assertSame(1, $item->answers()->count());

        // option d'une autre question refusée
        $foreign = QuestionOption::where('question_id', '!=', $item->question_id)->first()->id;
        $this->putJson($url, ['question_id' => $item->question_id, 'option_ids' => [$foreign]])->assertStatus(422);

        // plusieurs options sur une question à choix unique refusées
        if ($item->question->type !== 'm') {
            $this->putJson($url, ['question_id' => $item->question_id, 'option_ids' => $item->option_order])->assertStatus(422);
        }

        // décocher = tableau vide
        $this->putJson($url, ['question_id' => $item->question_id, 'option_ids' => []])->assertOk();
        $this->assertSame(0, $item->answers()->count());
    }

    public function test_answers_refused_after_deadline_and_attempt_autosubmitted(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->answerAll($a, 10);

        $this->travel(61)->minutes();

        $item = $a->items()->first();
        $this->putJson(route('attempt.answers', $a->token), ['question_id' => $item->question_id, 'option_ids' => []])->assertStatus(409);

        $a->refresh();
        $this->assertTrue($a->isDone());
        $this->assertSame('auto', $a->submit_mode);
        $this->assertSame(10, $a->score);
        $this->assertSame(3600, $a->duration_sec); // plafonné à l'échéance
    }

    public function test_close_expired_command_submits_abandoned_attempts(): void
    {
        $this->startAttempt();
        $this->travel(2)->hours();
        Artisan::call('qcm:close-expired');
        $a = Attempt::firstOrFail();
        $this->assertTrue($a->isDone());
        $this->assertSame('auto', $a->submit_mode);
        $this->assertSame(0, $a->score);
    }

    public function test_attempt_is_only_reachable_from_its_own_session(): void
    {
        $this->startAttempt();
        $token = $this->token();
        $this->flushSession();
        $this->get(route('attempt.show', $token))->assertNotFound();
        $this->putJson(route('attempt.answers', $token), ['question_id' => 1, 'option_ids' => []])->assertNotFound();
        $this->get(route('attempt.pdf', $token))->assertNotFound();
    }

    public function test_double_submit_does_not_rescore(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->answerAll($a, 5);
        $svc = app(AttemptService::class);
        $svc->submit($a, 'manuel');
        $this->answerAll($a); // refusé : terminée
        $svc->submit($a->fresh(), 'manuel');
        $this->assertSame(5, $a->fresh()->score);
        $this->assertSame(20, AttemptQuestion::where('attempt_id', $a->id)->whereNotNull('is_correct')->count());
    }

    public function test_threshold_is_snapshotted_at_submission(): void
    {
        \App\Models\Setting::set('threshold', 80);
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->answerAll($a, 14);
        app(AttemptService::class)->submit($a, 'manuel');
        $a->refresh();
        $this->assertSame(80, $a->threshold);
        $this->assertFalse($a->admis);
    }

    public function test_defaults_are_30_questions_in_35_minutes(): void
    {
        // Base neuve : aucun réglage enregistré → valeurs par défaut du code.
        \App\Models\Setting::query()->whereIn('key', ['questions_count', 'duration_min'])->delete();
        \Illuminate\Support\Facades\Cache::forget('qcm.settings');
        $this->assertSame(30, \App\Models\Setting::questionsCount());
        $this->assertSame(35, (int) \App\Models\Setting::get('duration_min'));

        $this->get('/')->assertSee('30 questions')->assertSee('35 minutes');
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->assertSame(30, $a->items()->count());
        $this->assertSame(35, $a->limit_min);
        $this->assertSame(35 * 60, (int) $a->started_at->diffInSeconds($a->deadline_at, true));
    }

    public function test_seeder_sets_30_35_without_overwriting_trainer_choice(): void
    {
        \App\Models\Setting::query()->delete();
        \Illuminate\Support\Facades\Cache::forget('qcm.settings');
        (new \Database\Seeders\DatabaseSeeder)->run();
        $this->assertSame('30', \App\Models\Setting::query()->find('questions_count')->value);
        $this->assertSame('35', \App\Models\Setting::query()->find('duration_min')->value);

        \App\Models\Setting::set('questions_count', 12);
        (new \Database\Seeders\DatabaseSeeder)->run();
        $this->assertSame(12, \App\Models\Setting::questionsCount());
    }
}