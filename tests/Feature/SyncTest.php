<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Models\Setting;
use App\Services\AttemptService;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/**
 * Ne rien perdre : enregistrement idempotent, resynchronisation après coupure, reprise sur un autre appareil,
 * délai de grâce, accès par jeton sans session ni CSRF.
 */
class SyncTest extends QcmTestCase
{
    private function open(): Attempt
    {
        $this->startAttempt();

        return Attempt::firstOrFail();
    }

    private function ms(): int
    {
        return now()->getTimestampMs();
    }

    /** @param array<int, array> $ops */
    private function sync(Attempt $a, array $ops, ?int $pos = null)
    {
        return $this->putJson(route('attempt.sync', $a->token), ['ops' => $ops, 'pos' => $pos]);
    }

    private function item(Attempt $a, int $i = 0): AttemptQuestion
    {
        return $a->items()->with('question.options')->get()[$i];
    }

    /** Ids des bonnes options d'un item (pour fabriquer des réponses justes). */
    private function good(AttemptQuestion $it): array
    {
        return $it->question->options->where('is_correct', true)->pluck('id')->all();
    }

    public function test_sync_stores_answers_flags_and_returns_the_full_state(): void
    {
        $a = $this->open();
        $i0 = $this->item($a, 0);
        $i1 = $this->item($a, 1);

        $r = $this->sync($a, [
            ['q' => $i0->question_id, 'opts' => [$i0->option_order[0]], 'ts' => $this->ms()],
            ['q' => $i1->question_id, 'flag' => true, 'ts' => $this->ms()],
        ], 3)->assertOk()->assertJsonPath('status', 'en_cours')->assertJsonPath('pos', 3);

        $this->assertSame([$i0->option_order[0]], $r->json("answers.{$i0->question_id}"));
        $this->assertTrue($r->json("flags.{$i1->question_id}"));
        $this->assertSame(2, $r->json('applied'));
        $this->assertSame(3, $a->fresh()->current_index);
    }

    public function test_duplicate_ops_are_idempotent(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $op = ['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $this->ms()];

        $this->sync($a, [$op, $op])->assertOk();
        $this->sync($a, [$op])->assertOk();
        $this->sync($a, [$op])->assertOk();

        $this->assertSame(1, $it->answers()->count(), 'Rejouer la même opération ne doit rien dupliquer.');
    }

    public function test_out_of_order_ops_last_write_wins(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $t = $this->ms();
        [$x, $y] = [$it->option_order[0], $it->option_order[1]];

        // La plus récente (y) arrive AVANT l'ancienne (x) : y doit rester.
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$y], 'ts' => $t]])->assertOk();
        $r = $this->sync($a, [['q' => $it->question_id, 'opts' => [$x], 'ts' => $t - 5000]])->assertOk();

        $this->assertSame([$y], $r->json("answers.{$it->question_id}"));
        $this->assertSame(1, $r->json('ignored'));
    }

    public function test_batch_after_a_wifi_cut_applies_everything(): void
    {
        $a = $this->open();
        $items = $a->items()->with('question.options')->get();
        $ops = $items->map(fn ($it, $k) => ['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $this->ms() - 20000 + $k])->all();

        $r = $this->sync($a, $ops)->assertOk();

        $this->assertSame(20, $r->json('applied'));
        $this->assertSame(20, AttemptQuestion::where('attempt_id', $a->id)->has('answers')->count());
    }

    public function test_invalid_ops_are_rejected_without_blocking_valid_ones(): void
    {
        $a = $this->open();
        $ok = $this->item($a, 0);
        $bad = $this->item($a, 1);
        $foreign = AttemptQuestion::where('attempt_id', '!=', $a->id)->count() ? 0 : \App\Models\QuestionOption::whereNotIn('id', $bad->option_order)->first()->id;

        $r = $this->sync($a, [
            ['q' => $ok->question_id, 'opts' => [$ok->option_order[0]], 'ts' => $this->ms()],
            ['q' => $bad->question_id, 'opts' => [$foreign], 'ts' => $this->ms()],            // option d'une autre question
            ['q' => 999999, 'opts' => [1], 'ts' => $this->ms()],                               // question inconnue
        ])->assertOk();

        $this->assertEqualsCanonicalizing([$bad->question_id, 999999], $r->json('rejected'));
        $this->assertSame(1, $ok->answers()->count());
        $this->assertSame(0, $bad->answers()->count());
    }

    public function test_single_choice_questions_refuse_several_options(): void
    {
        $a = $this->open();
        $single = $a->items()->with('question')->get()->first(fn ($i) => $i->question->type !== 'm');
        $r = $this->sync($a, [['q' => $single->question_id, 'opts' => $single->option_order, 'ts' => $this->ms()]])->assertOk();
        $this->assertSame([$single->question_id], $r->json('rejected'));
        $this->assertSame(0, $single->answers()->count());
    }

    public function test_unchecking_is_an_operation(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $t = $this->ms();
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $t]]);
        $r = $this->sync($a, [['q' => $it->question_id, 'opts' => [], 'ts' => $t + 100]])->assertOk();
        $this->assertArrayNotHasKey((string) $it->question_id, (array) $r->json('answers'));
        $this->assertSame(0, $it->answers()->count());
    }

    public function test_payload_limits_and_unknown_or_closed_attempts(): void
    {
        $a = $this->open();
        $many = array_fill(0, 201, ['q' => 1, 'opts' => [], 'ts' => 1]);
        $this->sync($a, $many)->assertStatus(422);
        $this->putJson(route('attempt.sync', 'INCONNU0000000000000000000'), ['ops' => []])->assertNotFound();

        app(AttemptService::class)->submit($a, 'manuel');
        $this->sync($a, [])->assertStatus(409)->assertJsonPath('status', 'termine');
    }

    public function test_attempt_works_without_session_and_without_csrf(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $this->flushSession();   // cookie de session perdu / expiré / vidé

        $this->get(route('attempt.show', $a->token))->assertOk();
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $this->ms()]])->assertOk();
        $this->postJson(route('attempt.submit', $a->token), ['ops' => []])->assertOk()->assertJsonPath('status', 'termine');
        $this->get(route('attempt.result', $a->token))->assertOk();
        $this->get(route('attempt.pdf', $a->token))->assertOk();
    }

    public function test_second_device_resumes_with_same_state_and_last_write_wins_between_devices(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $t = $this->ms();
        [$x, $y] = [$it->option_order[0], $it->option_order[1]];

        // Appareil A répond x
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$x], 'ts' => $t]])->assertOk();

        // Appareil B (autre session) ouvre le test avec le code : même état
        $this->flushSession();
        $page = $this->get(route('attempt.show', $a->token))->assertOk()->getContent();
        $this->assertStringContainsString((string) $x, $page);

        // B répond y (plus récent)
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$y], 'ts' => $t + 3000]])->assertOk();

        // A, resté avec x, renvoie une vieille modification : ignorée, et A reçoit l'état de B
        $r = $this->sync($a, [['q' => $it->question_id, 'opts' => [$x], 'ts' => $t + 1000]])->assertOk();
        $this->assertSame([$y], $r->json("answers.{$it->question_id}"));
    }

    public function test_future_timestamps_are_clamped(): void
    {
        $a = $this->open();
        $it = $this->item($a);
        $this->sync($a, [['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $this->ms() + 10 * 365 * 86400 * 1000]])->assertOk();
        $this->assertLessThanOrEqual($this->ms() + 2000, $it->fresh()->answer_ts, 'Une horloge détraquée ne doit pas gagner pour toujours.');
    }

    public function test_heartbeat_returns_state_and_server_clock(): void
    {
        $a = $this->open();
        $r = $this->sync($a, [])->assertOk();
        $this->assertEqualsWithDelta($this->ms(), $r->json('server_now'), 2000);
        $this->assertSame($a->deadline_at->getTimestampMs(), $r->json('deadline'));
        $this->assertSame(0, $r->json('applied'));
    }

    public function test_responses_never_leak_correct_answers_or_codes(): void
    {
        $inv = $this->invite();
        $this->startEvaluation($inv->code);
        $a = Attempt::firstOrFail();
        $it = $this->item($a);

        $json = $this->sync($a, [['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => $this->ms()]])->assertOk()->getContent();
        $page = $this->get(route('attempt.show', $a->token))->getContent();

        foreach ([$json, $page] as $body) {
            foreach (['is_correct', 'Explication', $inv->code, 'explanation'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }

    // ----- délai de grâce -----

    public function test_grace_accepts_answers_given_before_the_deadline_but_not_after(): void
    {
        Setting::set('grace_seconds', 120);
        $a = $this->open();
        $i0 = $this->item($a, 0);
        $i1 = $this->item($a, 1);
        $deadline = $a->deadline_at->getTimestampMs();

        $this->travelTo($a->deadline_at->copy()->addSeconds(30)); // le téléphone se reconnecte 30 s après la fin

        $r = $this->sync($a, [
            ['q' => $i0->question_id, 'opts' => $this->good($i0), 'ts' => $deadline - 10_000],  // donnée avant la fin
            ['q' => $i1->question_id, 'opts' => $this->good($i1), 'ts' => $deadline + 5_000],   // donnée après la fin
        ])->assertOk();

        $this->assertSame(1, $r->json('applied'));
        $this->assertSame(1, $r->json('ignored'));
        $this->assertSame(1, $a->fresh()->late_sync_count);
        $this->assertTrue($a->fresh()->isOpen(), 'La tentative reste ouverte pendant le délai de grâce.');

        $done = $this->postJson(route('attempt.submit', $a->token), ['ops' => []])->assertOk();
        $a->refresh();
        $this->assertSame('auto', $a->submit_mode);
        $this->assertEquals(1, $a->score, 'Seule la réponse donnée avant la fin compte.');
        $this->assertSame($a->limit_min * 60, $a->duration_sec, "Heure de fin plafonnée à l'échéance.");
    }

    public function test_after_the_grace_period_the_attempt_is_closed_with_what_the_server_has(): void
    {
        $a = $this->open();
        $i0 = $this->item($a, 0);
        $this->sync($a, [['q' => $i0->question_id, 'opts' => $this->good($i0), 'ts' => $this->ms()]])->assertOk();

        $this->travelTo($a->deadline_at->copy()->addSeconds(121));
        $this->sync($a, [['q' => $i0->question_id, 'opts' => [], 'ts' => $a->deadline_at->getTimestampMs() - 1000]])->assertStatus(409);

        $a->refresh();
        $this->assertTrue($a->isDone());
        $this->assertSame('auto', $a->submit_mode);
        $this->assertEquals(1, $a->score);
    }

    public function test_grace_zero_is_strict(): void
    {
        Setting::set('grace_seconds', 0);
        $a = $this->open();
        $it = $this->item($a);
        $this->travelTo($a->deadline_at->copy()->addSeconds(1));
        $this->sync($a, [['q' => $it->question_id, 'opts' => $this->good($it), 'ts' => $a->deadline_at->getTimestampMs() - 5000]])->assertStatus(409);
        $this->assertEquals(0, $a->fresh()->score);
    }

    public function test_close_expired_command_waits_for_the_grace_period(): void
    {
        $a = $this->open();
        $this->travelTo($a->deadline_at->copy()->addSeconds(60));
        Artisan::call('qcm:close-expired');
        $this->assertTrue($a->fresh()->isOpen());

        $this->travelTo($a->deadline_at->copy()->addSeconds(121));
        Artisan::call('qcm:close-expired');
        $this->assertTrue($a->fresh()->isDone());
    }

    public function test_submit_applies_the_last_pending_changes_first(): void
    {
        $a = $this->open();
        $items = $a->items()->with('question.options')->get();
        $ops = $items->take(7)->map(fn ($it, $k) => ['q' => $it->question_id, 'opts' => $this->good($it), 'ts' => $this->ms() - 5000 + $k])->values()->all();

        $this->postJson(route('attempt.submit', $a->token), ['ops' => $ops])->assertOk();

        $a->refresh();
        $this->assertEquals([7, 'manuel'], [$a->score, $a->submit_mode]);
    }

    public function test_grace_setting_is_editable_and_validated(): void
    {
        $this->actingAs($this->admin());
        $base = ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ]];
        $this->post('/admin/settings', $base + ['grace_seconds' => 601])->assertSessionHasErrors('grace_seconds');
        $this->post('/admin/settings', $base + ['grace_seconds' => -1])->assertSessionHasErrors('grace_seconds');
        $this->post('/admin/settings', $base + ['grace_seconds' => 90])->assertSessionHasNoErrors();
        $this->assertSame(90, Setting::graceSeconds());
        $this->get('/admin/settings')->assertOk()->assertSee('Délai de grâce');
    }

    public function test_admin_detail_shows_late_synchronised_answers(): void
    {
        $this->actingAs($this->admin());
        $a = $this->open();
        $a->update(['late_sync_count' => 3]);
        app(AttemptService::class)->submit($a, 'manuel');
        $this->get(route('admin.results.show', $a))->assertOk()->assertSee('3 réponse(s) synchronisée(s) après l');
    }

    // ----- 419 : jamais d'erreur brute -----

    public function test_expired_csrf_token_gives_a_friendly_redirect_not_a_raw_419(): void
    {
        Route::middleware('web')->post('/_419', fn () => throw new TokenMismatchException('x'));
        Route::middleware('web')->post('/admin/_419', fn () => throw new TokenMismatchException('x'));

        $this->post('/_419')->assertRedirect(route('home'))->assertSessionHas('status');
        $this->post('/admin/_419')->assertRedirect(route('admin.login'));
        $this->postJson('/_419')->assertStatus(419)->assertJsonPath('reload', true);
    }
}