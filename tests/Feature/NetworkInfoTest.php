<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\NetworkInfo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Détection de l'adresse du PC serveur : jeux de données réalistes (Wi-Fi + câble, VPN, cartes virtuelles, 169.254, aucun réseau…).
 */
class NetworkInfoTest extends TestCase
{
    use RefreshDatabase;

    private function iface(string $ip, bool $up = true): array
    {
        return ['address' => $ip, 'up' => $up];
    }

    private function net(array $ifaces, array $routes = [], array $names = [], ?string $ssid = 'FiberBox-Orange', array $own = []): NetworkInfo
    {
        return new NetworkInfo(fn () => $ifaces, fn () => $routes, fn () => $names, fn () => $ssid, fn () => $own ?: array_column($ifaces, 'address'));
    }

    public function test_private_and_link_local_ranges(): void
    {
        foreach (['10.0.0.5', '10.255.1.1', '172.16.0.1', '172.31.255.254', '192.168.1.8'] as $ip) {
            $this->assertTrue(NetworkInfo::isPrivate($ip), $ip);
        }
        foreach (['8.8.8.8', '172.15.0.1', '172.32.0.1', '192.169.1.1', '169.254.10.1', '127.0.0.1', 'pas une ip', '::1'] as $ip) {
            $this->assertFalse(NetworkInfo::isPrivate($ip), $ip);
        }
        $this->assertTrue(NetworkInfo::isLinkLocal('169.254.101.215'));
    }

    public function test_this_pc_case_one_real_address_and_four_inactive_169_254(): void
    {
        // Cas réel mesuré : 192.168.1.8 (Wi-Fi) + 4 adresses 169.254 inactives + boucle locale.
        $net = $this->net([
            $this->iface('169.254.101.215', false), $this->iface('169.254.128.94', false), $this->iface('169.254.209.74', false),
            $this->iface('192.168.1.8'), $this->iface('169.254.30.42', false), $this->iface('127.0.0.1'),
        ], ['192.168.1.8' => 55]);

        $c = $net->candidates();
        $this->assertCount(1, $c);
        $this->assertSame('192.168.1.8', $c[0]['address']);
        $this->assertSame('192.168.1.8', $net->selected()['address']);
    }

    public function test_169_254_without_network_is_never_proposed_even_when_up(): void
    {
        $this->assertSame([], $this->net([$this->iface('169.254.1.2')])->candidates());
        $this->assertNull($this->net([$this->iface('169.254.1.2')])->selected());
    }

    public function test_no_interface_at_all(): void
    {
        $net = $this->net([]);
        $this->assertSame([], $net->candidates());
        $this->assertNull($net->selected());
    }

    public function test_inactive_interfaces_are_ignored(): void
    {
        $this->assertSame([], $this->net([$this->iface('192.168.1.8', false)], ['192.168.1.8' => 25])->candidates());
    }

    public function test_wifi_plus_cable_prefers_the_main_connection_chosen_by_the_system(): void
    {
        $names = [
            '192.168.1.20' => ['alias' => 'Ethernet', 'description' => 'Realtek Gaming GbE', 'media' => '802.3', 'virtual' => false],
            '192.168.1.8' => ['alias' => 'Wi-Fi', 'description' => 'Intel Wi-Fi 6 AX201', 'media' => 'Native 802.11', 'virtual' => false],
        ];
        // Le câble a la plus petite métrique (connexion principale du système) : il passe en premier.
        $net = $this->net([$this->iface('192.168.1.8'), $this->iface('192.168.1.20')], ['192.168.1.8' => 55, '192.168.1.20' => 25], $names);

        $c = $net->candidates();
        $this->assertSame(['192.168.1.20', '192.168.1.8'], array_column($c, 'address'));
        $this->assertSame(['ethernet', 'wifi'], array_column($c, 'type'));
    }

    public function test_vpn_and_virtual_adapters_lose_even_with_a_default_route(): void
    {
        $names = [
            '10.8.0.2' => ['alias' => 'OpenVPN TAP', 'description' => 'TAP-Windows Adapter V9', 'media' => '', 'virtual' => false],
            '172.28.64.1' => ['alias' => 'vEthernet (WSL)', 'description' => 'Hyper-V Virtual Ethernet Adapter', 'media' => '', 'virtual' => true],
            '192.168.1.8' => ['alias' => 'Wi-Fi', 'description' => 'Intel Wi-Fi 6', 'media' => 'Native 802.11', 'virtual' => false],
        ];
        // Un VPN « plein tunnel » a une route par défaut très prioritaire (métrique 1) : il ne doit pas gagner.
        $net = $this->net([$this->iface('10.8.0.2'), $this->iface('172.28.64.1'), $this->iface('192.168.1.8')],
            ['10.8.0.2' => 1, '192.168.1.8' => 55], $names);

        $c = $net->candidates();
        $this->assertSame('192.168.1.8', $c[0]['address']);
        $this->assertSame('virtuelle', collect($c)->firstWhere('address', '10.8.0.2')['type']);
        $this->assertSame('virtuelle', collect($c)->firstWhere('address', '172.28.64.1')['type']);
    }

    public function test_without_names_the_route_metric_still_picks_a_sensible_address(): void
    {
        $net = $this->net([$this->iface('192.168.56.1'), $this->iface('192.168.1.8')], ['192.168.1.8' => 55]);   // 192.168.56.1 : sans route par défaut
        $this->assertSame('192.168.1.8', $net->selected()['address']);
    }

    public function test_admin_can_force_an_address_and_a_vanished_one_falls_back_to_auto(): void
    {
        $net = $this->net([$this->iface('192.168.1.8'), $this->iface('10.0.0.7')], ['192.168.1.8' => 25, '10.0.0.7' => 50]);
        $this->assertSame('192.168.1.8', $net->selected()['address']);

        Setting::set('room.selected_ip', '10.0.0.7');
        $this->assertSame('10.0.0.7', $net->selected()['address']);
        $this->assertTrue($net->selected()['forced']);

        Setting::set('room.selected_ip', '10.9.9.9');   // n'existe plus sur le PC
        $this->assertSame('192.168.1.8', $net->selected()['address']);
    }

    public function test_wifi_name_manual_override_wins_over_detection(): void
    {
        $net = $this->net([], [], [], 'FiberBox-Orange');
        $this->assertSame('FiberBox-Orange', $net->wifiName());
        \Illuminate\Support\Facades\Cache::forget('net.ssid');
        Setting::set('room.wifi_name', 'Salle-Formation');
        $this->assertSame('Salle-Formation', $net->wifiName());
    }

    public function test_url_omits_port_80(): void
    {
        $this->assertSame('http://192.168.1.8', NetworkInfo::url('192.168.1.8', 80));
        $this->assertSame('http://192.168.1.8:8080', NetworkInfo::url('192.168.1.8', 8080));
    }

    public function test_local_request_detection_includes_the_pcs_own_network_address_and_ipv6(): void
    {
        $net = $this->net([$this->iface('192.168.1.8')], [], [], null, ['192.168.1.8', 'fe80::1a2b', '2a01:cb04::5']);

        $this->assertTrue($net->isLocalRequest('127.0.0.1'));
        $this->assertTrue($net->isLocalRequest('::1'));
        $this->assertTrue($net->isLocalRequest('192.168.1.8'), "Ouvrir http://192.168.1.8 depuis le PC serveur lui-même est une requête locale.");
        $this->assertTrue($net->isLocalRequest('fe80::1a2b%12'), 'Identifiant de zone IPv6 ignoré.');
        $this->assertFalse($net->isLocalRequest('192.168.1.23'));    // un téléphone
        $this->assertFalse($net->isLocalRequest('2a01:cb04::99'));
        $this->assertFalse($net->isLocalRequest(null));
        $this->assertFalse($net->isLocalRequest(''));
    }

    public function test_qr_code_is_generated_offline(): void
    {
        $svg = NetworkInfo::qrSvg('http://192.168.1.8:8080');
        $this->assertStringStartsWith('<svg', $svg);
        $this->assertStringContainsString('<path', $svg);

        $m = NetworkInfo::qrMatrix('http://192.168.1.8:8080');
        $this->assertGreaterThanOrEqual(21, count($m));
        $this->assertCount(count($m), $m[0], 'La matrice du QR est carrée.');
        $values = array_unique(array_merge(...$m));
        sort($values);
        $this->assertSame([0, 1], $values);
    }
}