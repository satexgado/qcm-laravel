<?php

namespace Tests\Feature;

use App\Http\Controllers\RoomController;
use App\Models\Setting;
use App\Services\NetworkInfo;
use Illuminate\Support\Facades\Cache;

/** Nom mémorisable « qcm.local » : réglages, affichage sur la page Salle, script répondeur. */
class FriendlyNameTest extends QcmTestCase
{
    private function fakeNetwork(): void
    {
        $ifaces = [['address' => '192.168.1.8', 'up' => true]];
        $this->app->instance(NetworkInfo::class, new NetworkInfo(fn () => $ifaces, fn () => ['192.168.1.8' => 25], fn () => [], fn () => 'Salle-Wifi', fn () => ['192.168.1.8']));
        Cache::forget('net.ssid');
    }

    public function test_defaults_and_sanitising(): void
    {
        $this->assertTrue(Setting::mdnsEnabled());
        $this->assertSame('qcm', Setting::mdnsName());
        Setting::set('room.mdns_name', 'Salle-12');
        $this->assertSame('salle-12', Setting::mdnsName(), 'casse ramenée en minuscules');
        Setting::set('room.mdns_name', 'pas valide !');
        $this->assertSame('qcm', Setting::mdnsName(), 'valeur invalide : retour au défaut');
        Setting::set('room.mdns', '0');
        $this->assertFalse(Setting::mdnsEnabled());
    }

    public function test_friendly_names_use_the_chosen_name_and_the_computer_name(): void
    {
        $names = RoomController::friendlyNames(8080);
        $this->assertSame('http://qcm.local:8080', $names[0]);
        $host = strtolower((string) gethostname());
        if (preg_match('/^[a-z0-9-]{1,63}$/', $host)) {
            $this->assertContains("http://{$host}.local:8080", $names);
        }
        $this->assertSame('http://qcm.local', RoomController::friendlyNames(80)[0], 'le port 80 n\'est pas affiché');

        Setting::set('room.mdns', '0');
        $this->assertNotContains('http://qcm.local:8080', RoomController::friendlyNames(8080), 'désactivé : seul le nom du PC reste');
    }

    public function test_the_room_page_shows_the_friendly_names_next_to_the_ip(): void
    {
        $this->fakeNetwork();
        $html = $this->get('http://localhost:8080/salle')->assertOk()->getContent();
        $this->assertStringContainsString('192.168.1.8:8080', $html);
        $this->assertStringContainsString('qcm.local:8080', $html);
        $this->assertStringContainsString('sur iPhone, Mac et PC', $html);

        $this->get('/salle/state')->assertOk()->assertJsonPath('names.0', 'http://qcm.local:8080');
    }

    public function test_settings_screen_saves_and_validates_the_name(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/settings')->assertOk()->assertSee('Adresse mémorisable')->assertSee('qcm.local', false);

        $base = ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ]];
        foreach (['Pas Valide', 'majuscULES', str_repeat('a', 31), 'é-accent', 'a.b'] as $bad) {
            $this->post('/admin/settings', $base + ['room_mdns_name' => $bad])->assertSessionHasErrors('room_mdns_name');
        }
        $this->post('/admin/settings', $base + ['room_mdns' => '0', 'room_mdns_name' => 'salle-a'])->assertSessionHasNoErrors();
        $this->assertFalse(Setting::mdnsEnabled());
        $this->assertSame('salle-a', Setting::mdnsName());
    }

    public function test_the_responder_script_is_valid_php_and_guards_its_dependencies(): void
    {
        $path = base_path('deploy/windows/mdns-responder.php');
        $this->assertFileExists($path);
        exec('php -l '.escapeshellarg($path).' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));

        $src = file_get_contents($path);
        $this->assertStringContainsString("extension_loaded('sockets')", $src);
        $this->assertStringContainsString('MCAST_JOIN_GROUP', $src, 'IP_ADD_MEMBERSHIP n\'existe pas sous Windows');
    }

    public function test_launcher_firewall_and_diagnostic_know_the_responder(): void
    {
        $launcher = file_get_contents(base_path('deploy/windows/lancer-qcm.ps1'));
        $this->assertStringContainsString('mdns-responder.php', $launcher);
        $this->assertStringContainsString('$s.Mdns', $launcher, 'arrêté avec le lanceur');
        $this->assertStringContainsString('mdns-responder.php', file_get_contents(base_path('deploy/windows/arreter-qcm.ps1')), 'nettoyage des orphelins');
        $this->assertStringContainsString('5353', file_get_contents(base_path('deploy/windows/autoriser-pare-feu.ps1')));
        $this->assertStringContainsString('qcm.local', file_get_contents(base_path('deploy/windows/diagnostic.ps1')));
    }
}
