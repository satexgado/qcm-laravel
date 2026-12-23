<?php

namespace Tests\Feature;

use App\Http\Middleware\AdminLocalOnly;
use App\Models\Setting;
use App\Models\User;
use App\Services\NetworkInfo;

/**
 * Protection de l'espace formateur : tous les participants sont sur le même réseau.
 * (Les tests d'admin existants s'exécutent depuis 127.0.0.1 = le PC serveur.)
 */
class AdminAccessTest extends QcmTestCase
{
    private const PHONE = '192.168.1.23';

    private function fromIp(string $ip, array $headers = [])
    {
        $t = $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        return $headers ? $t->withHeaders($headers) : $t;
    }

    private function serverOwns(array $own): void
    {
        $this->app->instance(NetworkInfo::class, new NetworkInfo(fn () => [], fn () => [], fn () => [], fn () => null, fn () => $own));
    }

    private function adminUrls(): array
    {
        return ['/admin', '/admin/login', '/admin/results', '/admin/invitations', '/admin/stats', '/admin/bank', '/admin/backups', '/admin/settings', '/admin/export.xlsx', '/admin/surveys', '/admin/surveys/create'];
    }

    public function test_a_phone_cannot_reach_any_admin_page_by_default(): void
    {
        $this->serverOwns(['192.168.1.8']);
        $this->assertTrue(Setting::adminLocalOnly(), 'Protection activée par défaut.');

        foreach ($this->adminUrls() as $url) {
            $r = $this->fromIp(self::PHONE)->get($url);
            $this->assertSame(403, $r->getStatusCode(), "{$url} : un téléphone non connecté doit être refusé AVANT toute redirection vers la connexion.");
            $r->assertSee('Espace réservé au PC serveur');
        }
        // même un formateur déjà connecté (cookie volé, session ouverte) ne passe pas depuis un autre appareil
        $this->actingAs($this->admin());
        foreach ($this->adminUrls() as $url) {
            $this->fromIp(self::PHONE)->get($url)->assertForbidden();
        }
        $this->fromIp(self::PHONE)->post('/admin/room/ack')->assertForbidden();
        $this->fromIp(self::PHONE)->post('/admin/backups')->assertForbidden();
        $this->fromIp(self::PHONE)->post('/admin/settings', [])->assertForbidden();
    }

    public function test_a_login_attempt_from_a_phone_is_refused_before_any_password_check(): void
    {
        $this->serverOwns(['192.168.1.8']);
        $u = $this->admin();

        $this->fromIp(self::PHONE)->post('/admin/login', ['email' => $u->email, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();
    }

    public function test_the_server_pc_itself_is_allowed_under_every_form_of_its_address(): void
    {
        $this->serverOwns(['192.168.1.8', 'fe80::1a2b', '2a01:cb04::5']);

        foreach (['127.0.0.1', '::1', '192.168.1.8', 'fe80::1a2b', 'fe80::1a2b%12', '2a01:cb04::5'] as $ip) {
            $this->fromIp($ip)->get('/admin/login')->assertOk();
        }
        foreach (['192.168.1.9', '2a01:cb04::6', '10.0.0.1'] as $ip) {
            $this->fromIp($ip)->get('/admin/login')->assertForbidden();
        }
    }

    public function test_forged_proxy_headers_do_not_fool_the_restriction(): void
    {
        $this->serverOwns(['192.168.1.8']);
        $forged = [
            'X-Forwarded-For' => '127.0.0.1', 'X-Real-IP' => '127.0.0.1', 'Client-IP' => '127.0.0.1', 'X-Client-IP' => '127.0.0.1',
            'Forwarded' => 'for=127.0.0.1', 'X-Forwarded-Host' => 'localhost', 'X-Originating-IP' => '127.0.0.1', 'True-Client-IP' => '127.0.0.1',
        ];
        $this->fromIp(self::PHONE, $forged)->get('/admin/login')->assertForbidden();
        $this->fromIp(self::PHONE, ['X-Forwarded-For' => '::1, 127.0.0.1'])->post('/admin/login', ['email' => 'a@b.c', 'password' => 'x'])->assertForbidden();
    }

    public function test_participant_pages_stay_open_to_phones(): void
    {
        $this->serverOwns(['192.168.1.8']);
        foreach (['/', '/salle', '/salle/state'] as $url) {
            $this->fromIp(self::PHONE)->get($url)->assertOk();
        }
        $this->fromIp(self::PHONE)->post('/entrainement')->assertRedirect();
        $this->fromIp(self::PHONE)->post('/evaluation', ['code' => 'ZZZZZ-ZZZZZ'])->assertSessionHasErrors('code');   // refusé pour le code, pas pour l'adresse
    }

    public function test_the_admin_link_is_hidden_from_phones_but_not_from_the_server(): void
    {
        $this->serverOwns(['192.168.1.8']);
        $this->fromIp(self::PHONE)->get('/')->assertOk()->assertDontSee('Espace formateur');
        $this->fromIp('127.0.0.1')->get('/')->assertOk()->assertSee('Espace formateur');
    }

    public function test_protection_can_be_turned_off_from_the_server_and_then_phones_get_the_login_page(): void
    {
        $this->serverOwns(['192.168.1.8']);
        $this->actingAs($admin = $this->admin());
        $this->post('/admin/settings', $this->settingsPayload(['admin_local_only' => '0']))->assertSessionHasNoErrors();
        $this->assertFalse(Setting::adminLocalOnly());
        \Illuminate\Support\Facades\Auth::logout();   // le téléphone n'est pas le formateur : session vierge
        $this->flushSession();

        $this->fromIp(self::PHONE)->get('/admin/login')->assertOk();
        $this->fromIp(self::PHONE)->get('/')->assertSee('Espace formateur');

        // et se réactive d'un clic (même depuis un autre appareil : activer la protection ne présente aucun risque)
        $this->actingAs($admin);
        $this->fromIp(self::PHONE)->post('/admin/settings', $this->settingsPayload(['admin_local_only' => '1']))->assertSessionHasNoErrors();
        $this->assertTrue(Setting::adminLocalOnly());
        $this->fromIp(self::PHONE)->get('/admin/login')->assertForbidden();
    }

    public function test_a_remote_device_can_never_switch_the_protection_off(): void
    {
        // Défense en profondeur : même si le garde d'adresse était contourné, le contrôleur refuse de désactiver depuis un autre appareil.
        $this->serverOwns(['192.168.1.8']);
        $this->actingAs($this->admin());
        $this->withoutMiddleware(AdminLocalOnly::class);

        $this->fromIp(self::PHONE)->post('/admin/settings', $this->settingsPayload(['admin_local_only' => '0']))->assertSessionHasErrors('admin_local_only');
        $this->assertTrue(Setting::adminLocalOnly());
    }

    public function test_idle_logout_and_activity_extends_the_session(): void
    {
        $this->post('/admin/login', ['email' => ($u = $this->admin())->email, 'password' => 'password'])->assertRedirect(route('admin.results'));
        $this->get('/admin/results')->assertOk();

        $this->travel(19)->minutes();
        $this->get('/admin/results')->assertOk();            // 19 min : encore connecté (et l'activité prolonge)
        $this->travel(19)->minutes();
        $this->get('/admin/results')->assertOk();            // 19 min depuis la dernière action : toujours connecté

        $this->travel(21)->minutes();                        // 21 min sans rien faire : déconnecté
        $this->get('/admin/results')->assertRedirect(route('admin.login'))->assertSessionHas('status');
        $this->assertGuest();
        $this->get('/admin/stats')->assertRedirect(route('admin.login'));

        $this->post('/admin/login', ['email' => $u->email, 'password' => 'password'])->assertRedirect();   // vers la page demandée avant la déconnexion
        $this->get('/admin/results')->assertOk();
    }

    public function test_idle_delay_is_configurable_and_validated(): void
    {
        $this->post('/admin/login', ['email' => $this->admin()->email, 'password' => 'password']);
        $this->post('/admin/settings', $this->settingsPayload(['admin_idle_minutes' => 0]))->assertSessionHasErrors('admin_idle_minutes');
        $this->post('/admin/settings', $this->settingsPayload(['admin_idle_minutes' => 241]))->assertSessionHasErrors('admin_idle_minutes');
        $this->post('/admin/settings', $this->settingsPayload(['admin_idle_minutes' => 5]))->assertSessionHasNoErrors();
        $this->assertSame(5, Setting::adminIdleMinutes());

        $this->travel(6)->minutes();
        $this->get('/admin/results')->assertRedirect(route('admin.login'));
    }

    public function test_login_brute_force_is_limited_per_account_and_per_address(): void
    {
        $u = $this->admin();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/admin/login', ['email' => $u->email, 'password' => 'faux'.$i])->assertSessionHasErrors('password');
        }
        // 6e essai avec le BON mot de passe : refusé (compte+adresse verrouillés)
        $this->post('/admin/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors('password');
        $this->assertGuest();

        // Essais sur des comptes différents depuis la même adresse : verrou global après 15 échecs
        $this->travel(11)->minutes();
        for ($i = 0; $i < 15; $i++) {
            $this->post('/admin/login', ['email' => "inconnu{$i}@test.test", 'password' => 'x'])->assertSessionHasErrors('password');
        }
        $this->post('/admin/login', ['email' => $u->email, 'password' => 'password'])->assertSessionHasErrors('password');
        $this->assertGuest();

        // Le verrou se lève avec le temps
        $this->travel(11)->minutes();
        $this->post('/admin/login', ['email' => $u->email, 'password' => 'password'])->assertRedirect(route('admin.results'));
    }

    public function test_admin_pages_keep_their_security_headers(): void
    {
        $this->actingAs($this->admin());
        $r = $this->get('/admin/results')->assertOk();
        $this->assertSame('DENY', $r->headers->get('X-Frame-Options'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    private function settingsPayload(array $over = []): array
    {
        return $over + ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ]];
    }
}