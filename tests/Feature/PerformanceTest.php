<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Question;
use App\Services\QuestionPicker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Optimisations de performance : battement de cœur en lecture seule, API sans session, cache du tirage, journal des requêtes lentes. */
class PerformanceTest extends QcmTestCase
{
    private function open(): Attempt
    {
        $this->startAttempt();

        return Attempt::firstOrFail();
    }

    public function test_heartbeat_is_read_only_and_returns_the_full_state(): void
    {
        $a = $this->open();
        $it = $a->items()->with('question.options')->first();
        $this->putJson(route('attempt.sync', $a->token), ['ops' => [['q' => $it->question_id, 'opts' => [$it->option_order[0]], 'ts' => now()->getTimestampMs()]], 'pos' => 2])->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $r = $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => 2])->assertOk();
        $sql = collect(DB::getQueryLog())->pluck('query')->implode(' | ');

        $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete)\b/i', $sql);   // aucune écriture
        $this->assertSame(2, $r->json('pos'));
        $this->assertEquals([$it->option_order[0]], $r->json('answers')[(string) $it->question_id]);
        $this->assertSame(0, $r->json('applied'));
    }

    public function test_heartbeat_of_an_expired_attempt_reports_closed(): void
    {
        $a = $this->open();
        $a->update(['deadline_at' => now()->subMinutes(10)]);   // échéance + grâce (2 min) dépassées
        $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null])->assertStatus(409);
        $this->assertSame(Attempt::DONE, $a->fresh()->status);
    }

    public function test_quiz_api_sets_no_cookie_and_needs_no_session(): void
    {
        $a = $this->open();
        $r = $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null])->assertOk();
        $this->assertEmpty($r->headers->getCookies());
        $this->assertNotNull($r->headers->get('X-Content-Type-Options'));   // les en-têtes de sécurité restent appliqués
    }

    public function test_start_inserts_all_questions_in_one_query_and_submit_scores_correctly(): void
    {
        DB::enableQueryLog();
        $this->startAttempt();
        $inserts = collect(DB::getQueryLog())->filter(fn ($q) => str_starts_with($q['query'], 'insert into "attempt_questions"'))->count();
        $this->assertSame(1, $inserts);

        $a = Attempt::firstOrFail();
        foreach ($a->items as $it) {
            $this->assertIsArray($it->option_order);
        }
        $this->postJson(route('attempt.submit', $a->token), ['ops' => []])->assertOk();
        $a->refresh();
        $this->assertSame(Attempt::DONE, $a->status);
        $this->assertEquals($a->items()->where('is_correct', true)->count(), $a->score);
        $this->assertSame(0, $a->items()->whereNull('is_correct')->count());
    }

    public function test_active_question_cache_is_invalidated_when_the_bank_changes(): void
    {
        $this->assertNotEmpty(app(QuestionPicker::class)->pick(5));
        $this->assertTrue(Cache::has(QuestionPicker::CACHE_KEY));

        Question::first()->update(['is_active' => false]);
        $this->assertFalse(Cache::has(QuestionPicker::CACHE_KEY));
    }

    public function test_slow_requests_are_logged_without_the_attempt_token(): void
    {
        config(['qcm.slow_ms' => 1]);
        Log::spy();
        if (! defined('LARAVEL_START')) {
            define('LARAVEL_START', microtime(true) - 1);
        }
        $a = $this->open();
        $this->get(route('attempt.show', $a->token))->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'Requête lente') && ! str_contains($m, $a->token))->atLeast()->once();
    }
}
