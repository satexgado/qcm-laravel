<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\NetworkInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Page « Salle » (à projeter), état JSON, détection d'un changement d'adresse, commande console. */
class RoomTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Remplace la détection réelle par une adresse simulée. Les tableaux sont capturés PAR RÉFÉRENCE : modifier $ifaces ou $own
     * dans le test simule un changement de réseau (Laravel garde la même instance de contrôleur entre deux requêtes d'un test).
     */
    private function fakeNetwork(array &$ifaces, ?array &$own = null, ?string $ssid = 'Salle-Wifi'): void
    {
        $own ??= ['192.168.1.8'];
        $this->app->instance(NetworkInfo::class, new NetworkInfo(
            function () use (&$ifaces) { return $ifaces; },
            // Métrique croissante dans l'ordre de la liste : la première adresse est la connexion principale du système.
            function () use (&$ifaces) { return array_combine(array_column($ifaces, 'address'), array_map(fn ($i) => 25 + 25 * $i, array_keys(array_values($ifaces)))); },
            fn () => [],
            fn () => $ssid,
            function () use (&$own) { return $own; },
        ));
        Cache::forget('net.ssid');
    }
    private function up(string $ip): array
    {
        return ['address' => $ip, 'up' => true];
    }

    public function test_room_page_shows_the_lan_address_qr_and_wifi_even_when_opened_through_localhost(): void
    {
        $ifaces = [$this->up('192.168.1.8')];
        $this->fakeNetwork($ifaces);

        // Le formateur ouvre http://localhost:8080/salle sur le PC serveur : l'adresse affichée est celle du RÉSEAU, pas « localhost ».
        $html = $this->get('http://localhost:8080/salle')->assertOk()->getContent();

        $this->assertStringContainsString('192.168.1.8:8080', $html);
        $this->assertStringContainsString('Salle-Wifi', $html);
        $this->assertStringContainsString('<svg', $html);                // QR code en ligne, rien à charger
        $this->assertStringContainsString('Imprimer la fiche A4', $html);
        $this->assertStringContainsString('code personnel', $html);
    }

    public function test_state_json_structure_and_no_secret(): void
    {
        $ifaces = [$this->up('192.168.1.8'), $this->up('10.0.0.7')];
        $this->fakeNetwork($ifaces);

        $r = $this->getJson('http://192.168.1.8:8080/salle/state')->assertOk();
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        $r->assertJsonStructure(['address', 'port', 'url', 'qr', 'wifi', 'candidates', 'changed', 'announced', 'checked_at']);
        $this->assertSame('http://192.168.1.8:8080', $r->json('url'));
        $this->assertCount(2, $r->json('candidates'));
        $this->assertFalse($r->json('changed'));
        $this->assertSame(1, collect($r->json('candidates'))->where('selected', true)->count());
    }

    public function test_port_80_is_not_shown_in_the_url(): void
    {
        $ifaces = [$this->up('192.168.1.8')];
        $this->fakeNetwork($ifaces);
        $this->assertSame('http://192.168.1.8', $this->getJson('http://192.168.1.8/salle/state')->json('url'));
    }

    public function test_no_network_is_explained_not_an_error(): void
    {
        $ifaces = [['address' => '169.254.1.2', 'up' => true]];
        $this->fakeNetwork($ifaces);

        $this->get('/salle')->assertOk()->assertSee('Aucun réseau détecté');
        $r = $this->getJson('/salle/state')->assertOk();
        $this->assertNull($r->json('url'));
        $this->assertNull($r->json('qr'));
    }

    public function test_address_change_is_detected_after_the_page_was_shown_on_the_server(): void
    {
        $ifaces = [$this->up('192.168.1.8')];
        $own = ['192.168.1.8'];
        $this->fakeNetwork($ifaces, $own);

        // 1) la page est ouverte sur le PC serveur : cette adresse est « annoncée »
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('http://localhost:8080/salle')->assertOk();
        $this->assertSame('192.168.1.8', Setting::get('room.announced'));
        $this->assertFalse($this->getJson('/salle/state')->json('changed'));

        // 2) pendant la session, le routeur donne une autre adresse au PC
        $ifaces = [$this->up('192.168.1.55')];
        $own = ['192.168.1.55'];    // (même tableaux : le réseau du PC a changé)

        $s = $this->getJson('http://192.168.1.55:8080/salle/state')->assertOk();
        $this->assertTrue($s->json('changed'), "Le changement d'adresse doit être signalé.");
        $this->assertSame('http://192.168.1.55:8080', $s->json('url'));
        $this->assertSame('http://192.168.1.8:8080', $s->json('announced'));

        // 3) un participant qui ouvre /salle ne doit PAS faire disparaître l'alerte de l'admin
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.23'])->get('/salle')->assertOk();
        $this->assertTrue($this->getJson('/salle/state')->json('changed'));

        // 4) rouvrir la page DEPUIS le PC serveur = le formateur voit la nouvelle adresse : l'alerte s'efface
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.55'])->get('/salle')->assertOk();
        $this->assertFalse($this->getJson('/salle/state')->json('changed'));
    }

    public function test_admin_can_acknowledge_a_change_but_guests_cannot(): void
    {
        $ifaces = [$this->up('192.168.1.55')];
        $this->fakeNetwork($ifaces);
        Setting::set('room.announced', '192.168.1.8');

        $this->post('/admin/room/ack')->assertRedirect(route('admin.login'));
        $this->assertSame('192.168.1.8', Setting::get('room.announced'));

        $this->actingAs(\App\Models\User::factory()->create());
        $this->postJson('/admin/room/ack')->assertOk();
        $this->assertSame('192.168.1.55', Setting::get('room.announced'));
        $this->assertFalse($this->getJson('/salle/state')->json('changed'));
    }

    public function test_admin_pages_carry_the_watcher_and_the_room_link(): void
    {
        $ifaces = [$this->up('192.168.1.8')];
        $this->fakeNetwork($ifaces);
        $this->actingAs(\App\Models\User::factory()->create());

        $this->get('/admin/results')->assertOk()->assertSee('roomWatch', false)->assertSee('Page Salle');
    }

    public function test_settings_let_the_admin_force_an_address_and_a_wifi_name(): void
    {
        $ifaces = [$this->up('192.168.1.8'), $this->up('10.0.0.7')];
        $this->fakeNetwork($ifaces);
        $this->actingAs(\App\Models\User::factory()->create());
        $base = ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 1, 'duration' => 5, 'threshold' => 50],
            'normale' => ['questions' => 1, 'duration' => 5, 'threshold' => 50],
            'approfondie' => ['questions' => 1, 'duration' => 5, 'threshold' => 50],
        ]];
        \App\Models\Theme::create(['name' => 'x', 'position' => 0]);
        $q = \App\Models\Question::create(['code' => 'Q1', 'theme_id' => 1, 'type' => 'u', 'text' => 'q', 'explanation' => 'e', 'source' => 's']);
        $q->options()->create(['position' => 0, 'label' => 'a', 'is_correct' => true]);

        $this->get('/admin/settings')->assertOk()->assertSee('Réseau (page Salle)')->assertSee('10.0.0.7');

        $this->post('/admin/settings', $base + ['room_ip' => '10.0.0.7', 'room_wifi' => 'Salle B'])->assertSessionHasNoErrors();
        $this->assertSame('10.0.0.7', Setting::get('room.selected_ip'));
        $this->assertSame('http://10.0.0.7:8080', $this->getJson('http://x:8080/salle/state')->json('url'));
        $this->assertSame('Salle B', $this->getJson('/salle/state')->json('wifi'));

        $this->post('/admin/settings', $base + ['room_ip' => '10.9.9.9'])->assertSessionHasErrors('room_ip');   // adresse qui n'existe pas sur le PC
        $this->post('/admin/settings', $base + ['room_ip' => ''])->assertSessionHasNoErrors();                    // retour à l'automatique
        $this->assertNull(Setting::get('room.selected_ip'));
    }

    public function test_console_command_prints_the_address_and_a_qr_and_can_announce(): void
    {
        $ifaces = [$this->up('192.168.1.8')];
        $this->fakeNetwork($ifaces);

        $this->artisan('qcm:lan', ['--port' => 8080, '--announce' => true])->expectsOutputToContain('http://192.168.1.8:8080')->assertSuccessful();
        $this->assertSame('192.168.1.8', Setting::get('room.announced'));

        Artisan::call('qcm:lan', ['--port' => 8080, '--json' => true]);
        $j = json_decode(Artisan::output(), true);
        $this->assertSame('http://192.168.1.8:8080', $j['url']);
        $this->assertSame('Salle-Wifi', $j['wifi']);
        $this->assertGreaterThanOrEqual(21, count($j['matrix']));
    }

    public function test_console_command_fails_with_a_clear_message_when_there_is_no_network(): void
    {
        $ifaces = [];
        $this->fakeNetwork($ifaces);
        $this->artisan('qcm:lan')->expectsOutputToContain('Aucun réseau détecté')->assertFailed();
    }
}