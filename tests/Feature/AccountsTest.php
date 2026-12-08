<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** Comptes formateurs : création, changement/réinitialisation de mot de passe, suppression, sessions, journal d'audit. */
class AccountsTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;

    private function admin(string $email = 'a@example.test', string $password = 'Ancien-Mot-2026!'): User
    {
        return User::factory()->create(['name' => 'Alice', 'email' => $email, 'password' => Hash::make($password)]);
    }

    private function audit(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    public function test_the_accounts_screen_lists_trainers_and_is_in_the_menu(): void
    {
        $me = $this->admin();
        $this->actingAs($me);
        $this->get('/admin/accounts')->assertOk()->assertSee('Comptes formateurs (1)')->assertSee($me->email)->assertSee('Ajouter un formateur')->assertSee('Changer mon mot de passe')->assertSee('qcm:make-admin');
        $this->get('/admin/results')->assertSee('>Comptes<', false);
    }

    public function test_the_accounts_screen_shows_the_last_login_after_a_real_login(): void
    {
        $this->admin();
        $this->post('/admin/login', ['email' => 'a@example.test', 'password' => 'Ancien-Mot-2026!'])->assertRedirect();
        DB::table('users')->update(['last_login_at' => '2026-12-08 16:25:00']);   // tel que relu depuis SQLite : une chaîne

        $this->get('/admin/accounts')->assertOk()->assertSee('08/12/2026 16:25');
    }

    public function test_create_a_trainer_and_the_rules(): void
    {
        $this->actingAs($this->admin());
        $ok = ['name' => 'Bob', 'email' => 'Bob@Example.test', 'password' => 'Un-Bon-Mot-2026', 'password_confirmation' => 'Un-Bon-Mot-2026'];

        $this->post('/admin/accounts', $ok)->assertSessionHasNoErrors();
        $bob = User::where('email', 'bob@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('Un-Bon-Mot-2026', $bob->password));
        $this->assertSame(1, $this->audit('account_created'));

        $this->post('/admin/accounts', $ok)->assertSessionHasErrors('email');                                                                       // doublon
        $this->post('/admin/accounts', array_merge($ok, ['email' => 'c@example.test', 'password' => 'court', 'password_confirmation' => 'court']))->assertSessionHasErrors('password');
        $this->post('/admin/accounts', array_merge($ok, ['email' => 'd@example.test', 'password_confirmation' => 'autre']))->assertSessionHasErrors('password');
        $this->post('/admin/accounts', array_merge($ok, ['email' => 'pas-un-email']))->assertSessionHasErrors('email');
        $this->assertSame(2, User::count());
    }

    public function test_the_audit_log_never_stores_a_password(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/accounts', ['name' => 'Bob', 'email' => 'bob@example.test', 'password' => 'Secret-Tres-Long-1', 'password_confirmation' => 'Secret-Tres-Long-1']);
        $this->assertStringNotContainsString('Secret-Tres-Long', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_change_own_password(): void
    {
        $me = $this->admin();
        $this->actingAs($me);
        $new = ['current_password' => 'Ancien-Mot-2026!', 'password' => 'Nouveau-Mot-2026!', 'password_confirmation' => 'Nouveau-Mot-2026!'];

        $this->post('/admin/accounts/password', array_merge($new, ['current_password' => 'faux']))->assertSessionHasErrors('current_password', null, 'password');
        $this->post('/admin/accounts/password', array_merge($new, ['password' => 'court', 'password_confirmation' => 'court']))->assertSessionHasErrors('password', null, 'password');
        $this->post('/admin/accounts/password', array_merge($new, ['password' => 'Ancien-Mot-2026!', 'password_confirmation' => 'Ancien-Mot-2026!']))->assertSessionHasErrors('password', null, 'password');
        $this->assertTrue(Hash::check('Ancien-Mot-2026!', $me->fresh()->password), 'rien n\'a changé jusque-là');

        $this->post('/admin/accounts/password', $new)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Nouveau-Mot-2026!', $me->fresh()->password));
        $this->assertSame(1, $this->audit('password_changed'));
        $this->get('/admin/accounts')->assertOk();   // la session courante reste ouverte
    }

    public function test_wrong_current_password_is_throttled(): void
    {
        $me = $this->admin();
        $this->actingAs($me);
        RateLimiter::clear('account-pwd:'.$me->id);
        $bad = ['current_password' => 'faux', 'password' => 'Nouveau-Mot-2026!', 'password_confirmation' => 'Nouveau-Mot-2026!'];
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/accounts/password', $bad);
        }
        $good = ['current_password' => 'Ancien-Mot-2026!'] + $bad;
        $this->post('/admin/accounts/password', $good)->assertSessionHasErrors('current_password', null, 'password');   // même le bon est refusé pendant le blocage
        $this->assertTrue(Hash::check('Ancien-Mot-2026!', $me->fresh()->password));
    }

    public function test_other_sessions_are_closed_after_a_password_change(): void
    {
        $me = $this->admin();
        // Deux sessions ouvertes avec ce compte (empreinte du mot de passe d'origine).
        $stamp = hash('sha256', $me->password);
        $this->withSession(['pwd_stamp' => $stamp])->actingAs($me)->get('/admin/accounts')->assertOk();

        $me->forceFill(['password' => Hash::make('Change-Ailleurs-2026!')])->save();   // le mot de passe est changé depuis une autre session

        $this->withSession(['pwd_stamp' => $stamp])->actingAs($me->fresh())->get('/admin/accounts')->assertRedirect(route('admin.login'));
        $this->assertGuest();
    }

    public function test_sessions_older_than_this_feature_keep_working(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/accounts')->assertOk();   // pas d'empreinte en session : on la crée au lieu de déconnecter
    }

    public function test_login_records_the_last_connection_and_the_stamp(): void
    {
        $me = $this->admin('login@example.test', 'Mot-De-Passe-Long-1');
        $this->post('/admin/login', ['email' => 'login@example.test', 'password' => 'Mot-De-Passe-Long-1'])->assertRedirect();
        $this->assertNotNull($me->fresh()->last_login_at);
        $this->assertSame(1, $this->audit('login'));
        $this->assertSame(hash('sha256', $me->fresh()->password), session('pwd_stamp'));
    }

    public function test_login_ignores_the_case_of_the_email(): void
    {
        $this->admin('Casse@Example.test', 'Mot-De-Passe-Long-1');
        $this->post('/admin/login', ['email' => 'casse@EXAMPLE.test', 'password' => 'Mot-De-Passe-Long-1'])->assertRedirect(route('admin.results'));
        $this->assertAuthenticated();
    }

    public function test_reset_another_trainers_password_and_never_your_own(): void
    {
        $me = $this->admin();
        $bob = $this->admin('bob@example.test', 'Bob-Ancien-Mot-2026');
        $this->actingAs($me);

        $this->post("/admin/accounts/{$bob->id}/reset", ['password' => 'court', 'password_confirmation' => 'court'])->assertSessionHasErrors('password');
        $this->post("/admin/accounts/{$bob->id}/reset", ['password' => 'Reinitialise-2026!', 'password_confirmation' => 'Reinitialise-2026!'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Reinitialise-2026!', $bob->fresh()->password));
        $this->assertSame(1, $this->audit('password_reset'));

        $this->post("/admin/accounts/{$me->id}/reset", ['password' => 'Autre-Mot-De-Passe-1', 'password_confirmation' => 'Autre-Mot-De-Passe-1'])->assertRedirect();
        $this->assertTrue(Hash::check('Ancien-Mot-2026!', $me->fresh()->password), 'son propre mot de passe se change avec l\'ancien');
    }

    public function test_delete_rules(): void
    {
        $me = $this->admin();
        $bob = $this->admin('bob@example.test');
        $this->actingAs($me);

        $this->delete("/admin/accounts/{$me->id}")->assertRedirect();
        $this->assertNotNull(User::find($me->id), 'on ne supprime pas son propre compte');

        $this->delete("/admin/accounts/{$bob->id}")->assertRedirect();
        $this->assertNull(User::find($bob->id));
        $this->assertSame(1, $this->audit('account_deleted'));

        $this->assertSame(1, User::count(), 'le dernier compte est protégé');
    }

    public function test_access_is_limited_to_logged_in_trainers_on_the_server_pc(): void
    {
        $this->get('/admin/accounts')->assertRedirect(route('admin.login'));
        $this->post('/admin/accounts', [])->assertRedirect(route('admin.login'));

        $this->actingAs($this->admin());
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->get('/admin/accounts')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->post('/admin/accounts', [])->assertForbidden();
    }
}
