<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Services\AttemptService;
use App\Services\LiveBoard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Tableau de bord en direct : données, états de connexion, progression, aucun écrit en base sur le battement de cœur. */
class LiveDashboardTest extends QcmTestCase
{
    private function open(string $nom = 'Sidibé', string $prenom = 'Adama'): Attempt
    {
        $this->startAttempt($nom, $prenom);

        return Attempt::latest('id')->firstOrFail();
    }

    private function data(): array
    {
        return $this->getJson('/admin/live/data')->assertOk()->json();
    }

    private function nowMs(): int
    {
        return now()->getTimestampMs();
    }

    public function test_status_thresholds(): void
    {
        $now = 1_000_000_000;
        $this->assertSame('online', LiveBoard::status($now - 5_000, $now - 600_000, $now));
        $this->assertSame('online', LiveBoard::status($now - 35_000, $now - 600_000, $now));
        $this->assertSame('stale', LiveBoard::status($now - 36_000, $now - 600_000, $now));
        $this->assertSame('stale', LiveBoard::status($now - 90_000, $now - 600_000, $now));
        $this->assertSame('offline', LiveBoard::status($now - 91_000, $now - 600_000, $now));
        $this->assertSame('online', LiveBoard::status(null, $now - 10_000, $now), 'test qui vient de démarrer : en ligne en attendant le premier battement');
        $this->assertSame('offline', LiveBoard::status(null, $now - 600_000, $now), 'jamais vu depuis 10 minutes : déconnecté');
    }

    public function test_heartbeat_records_last_seen_without_any_database_write(): void
    {
        $a = $this->open();
        Cache::forget('seen:'.$a->id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null])->assertOk();

        $this->assertDoesNotMatchRegularExpression('/\b(insert|update|delete)\b/i', collect(DB::getQueryLog())->pluck('query')->implode(' | '));
        $seen = Cache::get('seen:'.$a->id);
        $this->assertEqualsWithDelta($this->nowMs(), $seen, 5000);
    }

    public function test_the_board_reports_progress_flags_time_and_connection(): void
    {
        $a = $this->open('Un', 'Candidat');
        $b = $this->open('Deux', 'Candidat');
        $c = $this->open('Trois', 'Candidat');
        foreach ($a->items()->with('question.options')->orderBy('position')->limit(3)->get() as $it) {
            AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $it->question->options->first()->id]);
        }
        $a->items()->orderBy('position')->first()->update(['flagged' => true]);
        $b->update(['deadline_at' => now()->addSeconds(50)]);
        $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null]);                  // a : vu à l'instant
        Cache::put('seen:'.$b->id, $this->nowMs() - 60_000, 180);                                            // b : instable
        Cache::put('seen:'.$c->id, $this->nowMs() - 300_000, 180);                                           // c : déconnecté
        $c->update(['started_at' => now()->subMinutes(10)]);

        $this->actingAs($this->admin());
        $d = $this->data();
        $rows = collect($d['open'])->keyBy('id');

        $this->assertCount(3, $rows);
        $this->assertSame(3, $rows[$a->id]['answered']);
        $this->assertSame(20, $rows[$a->id]['total']);
        $this->assertSame(1, $rows[$a->id]['flagged']);
        $this->assertSame('online', $rows[$a->id]['status']);
        $this->assertSame('stale', $rows[$b->id]['status']);
        $this->assertSame('offline', $rows[$c->id]['status']);
        $this->assertLessThanOrEqual(50, $rows[$b->id]['remaining']);
        $this->assertStringContainsString('Candidat', $rows[$a->id]['name']);

        $this->assertSame(3, $d['cards']['open']);
        $this->assertSame([1, 1, 1], [$d['cards']['online'], $d['cards']['stale'], $d['cards']['offline']]);
        $this->assertSame((int) round((3 / 20 * 100) / 3), $d['cards']['avgProgress']);
        $this->assertFalse($d['locked']);
    }

    public function test_leaving_the_page_and_finished_tests_show_up(): void
    {
        $a = $this->open();
        $done = $this->open('Fini', 'Deja');
        $a->update(['started_at' => now()->subMinutes(10)]);
        $s = $a->fresh()->started_at->getTimestampMs();
        DB::table('attempt_events')->insert(['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'vis', 'at_ms' => $s + 60_000]);   // parti, pas revenu
        app(AttemptService::class)->submit($done, 'manuel');

        $this->actingAs($this->admin());
        $d = $this->data();
        $row = collect($d['open'])->firstWhere('id', $a->id);

        $this->assertTrue($row['awayNow']);
        $this->assertSame(1, $row['leaves']);
        $this->assertSame(1, $d['cards']['leaving']);
        $this->assertSame(1, $d['cards']['doneToday']);
        $this->assertSame($done->id, $d['finished'][0]['id']);
        $this->assertSame($done->fresh()->pct, $d['finished'][0]['pct']);
        $this->assertCount(1, $d['open'], 'un test terminé ne figure plus parmi les tests en cours');
    }

    public function test_extra_time_is_shown_and_the_lock_flag_is_exposed(): void
    {
        $a = $this->open();
        $this->actingAs($this->admin());
        $this->post(route('admin.attempts.time', $a), ['minutes' => 5]);
        $this->post(route('admin.session.lock'), ['locked' => '1']);

        $d = $this->data();
        $this->assertSame(5, $d['open'][0]['extra']);
        $this->assertTrue($d['locked']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_participants(): void
    {
        $this->actingAs($this->admin());
        for ($i = 0; $i < 3; $i++) {
            $this->open('P'.$i, 'N'.$i);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->data();
        $few = count(DB::getQueryLog());

        for ($i = 3; $i < 25; $i++) {
            $this->open('P'.$i, 'N'.$i);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $d = $this->data();
        $many = count(DB::getQueryLog());

        $this->assertCount(25, $d['open']);
        $this->assertSame($few, $many, "le nombre de requêtes doit rester constant ($few avec 3 tests, $many avec 25)");
        $this->assertLessThanOrEqual(12, $many);
    }

    public function test_the_page_renders_and_is_in_the_menu(): void
    {
        $this->open();
        $this->actingAs($this->admin());
        $this->get('/admin/live')->assertOk()->assertSee('Tests en cours')->assertSee('Derniers tests terminés')->assertSee('liveBoard')->assertSee('>En direct<', false)->assertSee('Session en cours');
    }

    public function test_only_the_admin_on_the_server_pc_can_see_it(): void
    {
        $this->get('/admin/live')->assertRedirect(route('admin.login'));
        $this->getJson('/admin/live/data')->assertUnauthorized();

        $this->actingAs($this->admin());
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->get('/admin/live')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->getJson('/admin/live/data')->assertForbidden();
    }

    public function test_an_empty_room_is_handled(): void
    {
        $this->actingAs($this->admin());
        $d = $this->data();
        $this->assertSame([], $d['open']);
        $this->assertSame(0, $d['cards']['open']);
        $this->assertSame(0, $d['cards']['avgProgress']);
        $this->get('/admin/live')->assertOk();
    }
}
