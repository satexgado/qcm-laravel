<?php

namespace Tests\Feature;

use App\Exports\ResultsExport;
use App\Models\Attempt;
use App\Models\Setting;
use App\Services\AttemptEventSummary;
use App\Services\AttemptService;
use App\Services\TypeFilter;
use Illuminate\Support\Facades\DB;

/** Journal des sorties de la page : enregistrement idempotent, bornes, résumé, écrans du formateur, export, réglages. */
class LeaveLogTest extends QcmTestCase
{
    private function open(): Attempt
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        // Test commencé il y a 10 minutes : les événements de test peuvent être datés dans le passé sans être « futurs ».
        $a->update(['started_at' => now()->subMinutes(10), 'deadline_at' => now()->addMinutes(25)]);

        return $a->fresh();
    }

    private function nowMs(): int
    {
        return now()->getTimestampMs();
    }

    private function sync(Attempt $a, array $events, array $ops = [])
    {
        return $this->putJson(route('attempt.sync', $a->token), ['ops' => $ops, 'pos' => null, 'events' => $events]);
    }

    private function eventRows(Attempt $a): array
    {
        return DB::table('attempt_events')->where('attempt_id', $a->id)->orderBy('at_ms')->orderBy('id')->get()->map(fn ($r) => [$r->kind, (int) $r->at_ms])->all();
    }

    public function test_events_are_stored_and_replays_are_harmless(): void
    {
        $a = $this->open();
        $t = $a->started_at->getTimestampMs();
        $events = [['k' => 'leave', 'ts' => $t + 5000, 'src' => 'vis'], ['k' => 'return', 'ts' => $t + 15000, 'src' => 'vis']];

        $this->sync($a, $events)->assertOk();
        $this->assertSame([['leave', $t + 5000], ['return', $t + 15000]], $this->eventRows($a));

        $this->sync($a, $events)->assertOk();   // même lot renvoyé (réponse perdue, nouvel essai)
        $this->assertCount(2, $this->eventRows($a));
    }

    public function test_a_plain_heartbeat_still_writes_nothing(): void
    {
        $a = $this->open();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null])->assertOk();
        $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete)\b/i', collect(DB::getQueryLog())->pluck('query')->implode(' | '));
    }

    public function test_timestamps_are_clamped_and_late_events_are_ignored(): void
    {
        $a = $this->open();
        $start = $a->started_at->getTimestampMs();
        $now = $this->nowMs();

        $this->sync($a, [['k' => 'leave', 'ts' => $start - 99999, 'src' => 'vis'], ['k' => 'return', 'ts' => $now + 99999999, 'src' => 'vis']])->assertOk();
        $rows = $this->eventRows($a);
        $this->assertSame($start, $rows[0][1], 'jamais avant le début');
        $this->assertLessThanOrEqual($this->nowMs() + 2500, $rows[1][1], 'jamais dans le futur');

        // Après l'échéance (dans le délai de grâce) : seul ce qui est daté AVANT l'échéance est accepté.
        $a->update(['deadline_at' => now()->subSeconds(20)]);
        $deadline = $a->fresh()->deadline_at->getTimestampMs();
        $this->sync($a, [['k' => 'leave', 'ts' => $deadline - 10000, 'src' => 'vis'], ['k' => 'return', 'ts' => $deadline + 5000, 'src' => 'vis']])->assertOk();
        $times = array_column($this->eventRows($a), 1);
        $this->assertContains($deadline - 10000, $times);
        $this->assertNotContains($deadline + 5000, $times);
    }

    public function test_closed_attempts_ignore_events(): void
    {
        $a = $this->open();
        app(AttemptService::class)->submit($a, 'manuel');
        $this->sync($a, [['k' => 'leave', 'ts' => $this->nowMs(), 'src' => 'vis']])->assertStatus(409);
        $this->assertSame([], $this->eventRows($a));
    }

    public function test_the_per_attempt_cap_and_payload_limits(): void
    {
        $a = $this->open();
        $t = $a->started_at->getTimestampMs();
        $rows = [];
        for ($i = 0; $i < 499; $i++) {
            $rows[] = ['attempt_id' => $a->id, 'kind' => $i % 2 ? 'return' : 'leave', 'src' => 'vis', 'at_ms' => $t + 100 + $i];
        }
        DB::table('attempt_events')->insert($rows);

        $batch = [];
        for ($i = 0; $i < 5; $i++) {
            $batch[] = ['k' => 'leave', 'ts' => $t + 100000 + $i * 1000, 'src' => 'vis'];
        }
        $this->sync($a, $batch)->assertOk();
        $this->assertSame(AttemptService::MAX_EVENTS, DB::table('attempt_events')->where('attempt_id', $a->id)->count());

        $this->sync($a, [['k' => 'explode', 'ts' => 1]])->assertStatus(422);
        $this->sync($a, array_fill(0, 51, ['k' => 'leave', 'ts' => $t + 200000]))->assertStatus(422);
    }

    public function test_the_setting_can_turn_the_log_off(): void
    {
        Setting::set('track_leaves', '0');
        $a = $this->open();
        $this->sync($a, [['k' => 'leave', 'ts' => $a->started_at->getTimestampMs() + 1000, 'src' => 'vis']])->assertOk();
        $this->assertSame([], $this->eventRows($a));
        $html = $this->get(route('attempt.show', $a->token))->assertOk()->getContent();
        $this->assertStringContainsString('track\u0022:false', $html);
    }

    public function test_the_log_needs_no_session_and_sets_no_cookie(): void
    {
        $a = $this->open();
        $r = $this->sync($a, [['k' => 'leave', 'ts' => $a->started_at->getTimestampMs() + 500, 'src' => 'vis']])->assertOk();
        $this->assertEmpty($r->headers->getCookies());
    }

    public function test_summary_pairs_events_closes_a_trailing_leave_and_applies_the_threshold(): void
    {
        $a = $this->open();
        $s = $a->started_at->getTimestampMs();
        DB::table('attempt_events')->insert([
            ['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'vis', 'at_ms' => $s + 10_000],
            ['attempt_id' => $a->id, 'kind' => 'return', 'src' => 'vis', 'at_ms' => $s + 40_000],   // 30 s : significative
            ['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'blur', 'at_ms' => $s + 60_000],
            ['attempt_id' => $a->id, 'kind' => 'return', 'src' => 'blur', 'at_ms' => $s + 62_000],   // 2 s : brève
            ['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'hide', 'at_ms' => $s + 100_000],   // jamais refermée
        ]);

        $sum = AttemptEventSummary::compute($a->id, $s, $s + 160_000, 5);
        $this->assertCount(3, $sum['items']);
        $this->assertSame(2, $sum['count'], '30 s et 60 s comptent, 2 s non');
        $this->assertSame(90, $sum['away']);
        $this->assertSame([10, 30, true], [$sum['items'][0]['at'], $sum['items'][0]['dur'], $sum['items'][0]['significant']]);
        $this->assertFalse($sum['items'][1]['significant']);
        $this->assertSame(60, $sum['items'][2]['dur'], 'sortie restée ouverte : refermée à la fin du test');

        $this->assertSame(3, AttemptEventSummary::compute($a->id, $s, $s + 160_000, 1)['count'], 'seuil 1 s : les trois comptent');
        $this->assertSame(1, AttemptEventSummary::compute($a->id, $s, $s + 160_000, 45)['count'], 'seuil 45 s : seule la dernière (60 s)');
    }

    public function test_submit_stores_the_summary_and_accepts_last_events(): void
    {
        $a = $this->open();
        $s = $a->started_at->getTimestampMs();
        $this->postJson(route('attempt.submit', $a->token), ['ops' => [], 'events' => [
            ['k' => 'leave', 'ts' => $s + 1000, 'src' => 'vis'], ['k' => 'return', 'ts' => $s + 31000, 'src' => 'vis'],
        ]])->assertOk();

        $a->refresh();
        $this->assertSame(1, $a->leave_count);
        $this->assertSame(30, $a->away_seconds);
    }

    public function test_trainer_screens_and_export_show_the_leaves(): void
    {
        $a = $this->open();
        $s = $a->started_at->getTimestampMs();
        DB::table('attempt_events')->insert([
            ['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'vis', 'at_ms' => $s + 120_000],
            ['attempt_id' => $a->id, 'kind' => 'return', 'src' => 'vis', 'at_ms' => $s + 165_000],
        ]);
        $a = app(AttemptService::class)->submit($a, 'manuel');

        $this->actingAs($this->admin());
        $this->get(route('admin.results.show', $a))->assertOk()->assertSee('Sorties de la page pendant le test')->assertSee('2 min 00 s')->assertSee('0 min 45 s')->assertSee('1 sortie(s) significative(s)');
        $this->get('/admin/results?type=tous')->assertOk()->assertSee('⚠ 1')->assertSee('Sorties');
        $this->get('/admin/results?type=tous&sort=sorties&dir=desc')->assertOk();

        $sheet = (new ResultsExport(TypeFilter::ALL))->sheets()[0]->array();
        $this->assertSame(['Sorties de la page', 'Temps hors page (s)'], array_slice($sheet[0], -2));
        $this->assertSame([1, 45], array_slice($sheet[1], -2));
    }

    public function test_a_test_without_leaves_shows_no_block(): void
    {
        $a = app(AttemptService::class)->submit($this->open(), 'manuel');
        $this->actingAs($this->admin());
        $this->get(route('admin.results.show', $a))->assertOk()->assertDontSee('Sorties de la page pendant le test');
    }

    public function test_settings_screen_and_validation(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/settings')->assertOk()->assertSee('Enregistrer les sorties de la page')->assertSee('Absence significative');

        $base = ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ]];
        $this->post('/admin/settings', $base + ['leave_min_seconds' => 500])->assertSessionHasErrors('leave_min_seconds');
        $this->post('/admin/settings', $base + ['track_leaves' => '0', 'leave_min_seconds' => 12])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::trackLeaves());
        $this->assertSame(12, Setting::leaveMinSeconds());
    }
}
