<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Participant;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Services\AttemptService;
use Illuminate\Support\Facades\Hash;

class AdminTest extends QcmTestCase
{
    private function admin(): User
    {
        return User::factory()->create(['password' => Hash::make('Dev-Only-Pass-2026!')]);
    }

    public function test_guests_are_redirected_from_every_admin_page(): void
    {
        foreach (['results', 'stats', 'bank', 'settings', 'export.xlsx'] as $p) {
            $this->get("/admin/$p")->assertRedirect(route('admin.login'));
        }
        $this->post('/admin/bank/bulk', ['scope' => 'all', 'on' => 0])->assertRedirect(route('admin.login'));
        $this->post('/admin/settings', [])->assertRedirect(route('admin.login'));
        $this->post('/admin/participants/1/authorize')->assertRedirect(route('admin.login'));
        $this->assertSame(32, Question::where('is_active', true)->count());
    }

    public function test_login_success_failure_and_throttle(): void
    {
        $u = $this->admin();
        $this->post('/admin/login', ['email' => $u->email, 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->post('/admin/login', ['email' => $u->email, 'password' => 'Dev-Only-Pass-2026!'])->assertRedirect(route('admin.results'));
        $this->assertAuthenticatedAs($u);
        $this->post('/admin/logout')->assertRedirect(route('home'));
        $this->assertGuest();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => 'x@y.test', 'password' => 'bad']);
        }
        $this->post('/admin/login', ['email' => 'x@y.test', 'password' => 'bad'])->assertSessionHasErrors('password');
    }

    public function test_pages_render_and_results_filter_by_name_accent_insensitive(): void
    {
        $this->actingAs($this->admin());
        $this->startAttempt('Sidibé', 'Adama');
        $a = Attempt::firstOrFail();
        app(AttemptService::class)->submit($a, 'manuel');

        $this->get('/admin/results?q=sidibe')->assertOk()->assertSee('SIDIBE');
        $this->get('/admin/results?q=zzz')->assertOk()->assertSee('Aucun résultat');
        $this->get('/admin/results?status=non&sort=score&dir=asc')->assertOk()->assertSee('SIDIBE');
        $this->get('/admin/results?status=admis')->assertOk()->assertDontSee('SIDIBE');
        $this->get("/admin/results/{$a->id}")->assertOk()->assertSee('Explication');
        $this->get('/admin/stats')->assertOk()->assertSee('Questions les plus ratées');
        $this->get('/admin/bank')->assertOk()->assertSee('Q001');
        $this->get('/admin/settings')->assertOk();
    }

    public function test_authorize_retry_unblocks_participant(): void
    {
        $this->actingAs($this->admin());
        $this->startAttempt();
        app(AttemptService::class)->submit(Attempt::firstOrFail(), 'manuel');
        $p = Participant::firstOrFail();

        $this->post("/admin/participants/{$p->id}/authorize")->assertRedirect();
        $this->assertTrue($p->fresh()->retry_authorized);
    }

    public function test_bank_bulk_actions_and_picker_respects_inactive(): void
    {
        $this->actingAs($this->admin());
        $themeId = Question::first()->theme_id;

        $this->post('/admin/bank/bulk', ['scope' => 'theme', 'scope_theme' => $themeId, 'on' => 0])->assertRedirect();
        $this->assertSame(24, Question::where('is_active', true)->count());

        $this->post('/admin/bank/bulk', ['scope' => 'type', 'scope_type' => 'v', 'on' => 0]);
        $this->post('/admin/bank/bulk', ['scope' => 'filtered', 'q' => 'Question 1', 'on' => 1]);
        $this->post('/admin/bank/bulk', ['scope' => 'selected', 'ids' => [Question::first()->id], 'on' => 0]);

        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $inactive = Question::where('is_active', false)->pluck('id');
        $this->assertCount(0, $a->items()->whereIn('question_id', $inactive)->get());

        $this->post('/admin/bank/bulk', ['scope' => 'all', 'on' => 1]);
        $this->assertSame(32, Question::where('is_active', true)->count());
    }

    public function test_settings_validation_and_access_code_change(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/settings', ['threshold' => 150, 'duration_min' => 60, 'questions_count' => 10, 'title' => 'T'])->assertSessionHasErrors('threshold');
        $this->post('/admin/settings', ['threshold' => 50, 'duration_min' => 0, 'questions_count' => 10, 'title' => 'T'])->assertSessionHasErrors('duration_min');

        $this->post('/admin/settings', ['threshold' => 50, 'duration_min' => 45, 'questions_count' => 10, 'title' => 'Mon QCM', 'access_code' => 'Nouveau-Code'])->assertSessionHasNoErrors();
        $this->assertSame('50', (string) Setting::get('threshold'));
        $this->assertTrue(Hash::check('nouveau-code', Setting::get('access_code')));

        // blank = conserve le code existant
        $this->post('/admin/settings', ['threshold' => 50, 'duration_min' => 45, 'questions_count' => 10, 'title' => 'Mon QCM'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('nouveau-code', Setting::get('access_code')));
    }

    public function test_excel_and_pdf_exports_download(): void
    {
        $this->actingAs($this->admin());
        $this->startAttempt('=cmd', 'Test');
        $a = Attempt::firstOrFail();
        app(AttemptService::class)->submit($a, 'manuel');

        $res = $this->get('/admin/export.xlsx')->assertOk();
        $this->assertStringContainsString('spreadsheetml', $res->headers->get('content-type'));
        $pdf = $this->get("/admin/results/{$a->id}/pdf")->assertOk();
        $this->assertStringContainsString('application/pdf', $pdf->headers->get('content-type'));
    }

    public function test_candidate_can_download_own_pdf(): void
    {
        $this->startAttempt();
        $a = Attempt::firstOrFail();
        app(AttemptService::class)->submit($a, 'manuel');
        $this->get(route('attempt.pdf', $a->token))->assertOk();
    }

    public function test_questions_count_setting_drives_the_draw_and_is_validated(): void
    {
        $this->actingAs($this->admin());
        $base = ['threshold' => 60, 'duration_min' => 60, 'title' => 'T'];

        // plus que de questions actives (32) ou nul : refusé
        $this->post('/admin/settings', $base + ['questions_count' => 33])->assertSessionHasErrors('questions_count');
        $this->post('/admin/settings', $base + ['questions_count' => 0])->assertSessionHasErrors('questions_count');

        $this->post('/admin/settings', $base + ['questions_count' => 10])->assertSessionHasNoErrors();
        $this->get('/')->assertSee('10 questions');

        $this->startAttempt();
        $a = Attempt::firstOrFail();
        $this->assertSame(10, $a->items()->count());

        app(AttemptService::class)->submit($a, 'manuel');
        $this->assertSame(10, $a->fresh()->total);
        $this->get('/admin/stats')->assertOk();
    }
}