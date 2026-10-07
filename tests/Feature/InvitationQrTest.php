<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Invitation;
use App\Services\InvitationService;
use App\Services\NetworkInfo;
use Illuminate\Support\Facades\Cache;

/** QR code personnel : lien /e/{code}, confirmation sans démarrage, fenêtre QR et planche de cartes de l'admin. */
class InvitationQrTest extends QcmTestCase
{
    private function fakeNetwork(?string $ip = '192.168.1.8'): void
    {
        $ifaces = $ip ? [['address' => $ip, 'up' => true]] : [];
        $this->app->instance(NetworkInfo::class, new NetworkInfo(
            fn () => $ifaces,
            fn () => $ip ? [$ip => 25] : [],
            fn () => [],
            fn () => 'Salle-Wifi',
            fn () => $ip ? [$ip] : [],
        ));
        Cache::forget('net.ssid');
    }

    private function invitation(string $nom = 'Sidibé', string $prenom = 'Adama', string $type = 'normale'): Invitation
    {
        return app(InvitationService::class)->create($nom, $prenom, TestType::from($type));
    }

    public function test_qr_endpoint_encodes_the_lan_address_not_localhost(): void
    {
        $this->fakeNetwork();
        $inv = $this->invitation();
        $this->actingAs($this->admin());

        $json = $this->getJson('http://localhost:8080/admin/invitations/'.$inv->id.'/qr')->assertOk()->json();

        $this->assertSame('http://192.168.1.8:8080/e/'.$inv->code, $json['url']);
        $this->assertStringContainsString('<svg', $json['svg']);
        $this->assertSame(NetworkInfo::qrSvg($json['url']), $json['svg']);
        $this->assertSame($inv->code, $json['code']);
        $this->assertStringNotContainsString('localhost', $json['url']);
    }

    public function test_qr_endpoint_without_network_address_or_for_a_finished_invitation_gives_no_qr(): void
    {
        $this->fakeNetwork(null);
        $inv = $this->invitation();
        $this->actingAs($this->admin());
        $this->getJson('/admin/invitations/'.$inv->id.'/qr')->assertOk()->assertJson(['url' => null, 'svg' => null, 'code' => $inv->code]);

        $this->fakeNetwork();
        $this->get('/e/'.$inv->code); // sans effet
        $this->post('/evaluation', ['code' => $inv->code]);
        Attempt::firstOrFail()->update(['status' => 'termine']);
        $this->getJson('/admin/invitations/'.$inv->id.'/qr')->assertOk()->assertJson(['url' => null]);
    }

    public function test_qr_and_cards_are_reserved_to_the_admin(): void
    {
        $this->fakeNetwork();
        $inv = $this->invitation();

        $this->get('/admin/invitations/'.$inv->id.'/qr')->assertRedirect();      // non connecté → login
        $this->get('/admin/invitations/cartes')->assertRedirect();

        $this->actingAs($this->admin());
        $this->get('/admin/invitations/'.$inv->id.'/qr', ['REMOTE_ADDR' => '192.168.1.50'])->assertStatus(403);
    }

    public function test_personal_link_confirms_without_starting_anything(): void
    {
        $this->invitation('Diallo', 'Fatou', 'approfondie');
        $inv = Invitation::firstOrFail();

        $this->get('/e/'.strtolower(str_replace('-', ' ', $inv->code)))
            ->assertOk()->assertSee('Fatou DIALLO')->assertSee($inv->type->questions().' questions')->assertSee("Commencer l'évaluation")
            ->assertSee('name="code" value="'.$inv->code.'"', false);

        $this->assertSame(0, Attempt::count());        // un simple aperçu de lien ne lance pas le chrono
        $this->assertNull($inv->fresh()->attempt);
    }

    public function test_confirmation_post_starts_then_resumes_and_refuses_reuse(): void
    {
        $inv = $this->invitation();

        $this->post('/evaluation', ['code' => $inv->code])->assertRedirect();
        $attempt = Attempt::firstOrFail();

        $this->get('/e/'.$inv->code)->assertOk()->assertSee('Reprendre mon évaluation');   // reprise
        $this->post('/evaluation', ['code' => $inv->code])->assertRedirect(route('attempt.show', $attempt->token));
        $this->assertSame(1, Attempt::count());

        $attempt->update(['status' => 'termine']);
        $this->get('/e/'.$inv->code)->assertOk()->assertSee('déjà été utilisé')->assertDontSee('Adama');
    }

    public function test_unknown_revoked_and_bruteforce_links_do_not_reveal_anything(): void
    {
        $inv = $this->invitation();
        app(InvitationService::class)->revoke($inv);
        $this->get('/e/'.$inv->code)->assertOk()->assertSee('annulée')->assertDontSee('Adama');

        for ($i = 0; $i < 8; $i++) {
            $this->get('/e/ZZZZZ-ZZZZ'.($i % 9 + 1))->assertOk()->assertSee('Code inconnu');
        }
        $valid = $this->invitation('Autre', 'Personne');
        $this->get('/e/'.$valid->code)->assertOk()->assertSee("Trop d'essais")->assertDontSee('Personne');
    }

    public function test_cards_sheet_lists_only_pending_invitations_with_qr_and_code(): void
    {
        $this->fakeNetwork();
        $a = $this->invitation('Alpha', 'Un');
        $b = $this->invitation('Bravo', 'Deux', 'approfondie');
        $used = $this->invitation('Used', 'Trois');
        $revoked = $this->invitation('Revo', 'Quatre');
        $this->post('/evaluation', ['code' => $used->code]);
        app(InvitationService::class)->revoke($revoked);
        $this->actingAs($this->admin());

        $html = $this->get('/admin/invitations/cartes')->assertOk()->getContent();
        $this->assertStringContainsString($a->code, $html);
        $this->assertStringContainsString($b->code, $html);
        $this->assertStringNotContainsString($used->code, $html);
        $this->assertStringNotContainsString($revoked->code, $html);
        $this->assertSame(2, substr_count($html, '<svg'));
        $this->assertStringContainsString('Salle-Wifi', $html);

        $only = $this->get('/admin/invitations/cartes?type=approfondie')->getContent();
        $this->assertStringContainsString($b->code, $only);
        $this->assertStringNotContainsString($a->code, $only);

        $one = $this->get('/admin/invitations/cartes?ids='.$a->id)->getContent();
        $this->assertStringContainsString($a->code, $one);
        $this->assertStringNotContainsString($b->code, $one);
    }

    public function test_invitations_page_offers_qr_buttons(): void
    {
        $this->fakeNetwork();
        $inv = $this->invitation();
        $this->actingAs($this->admin());
        $this->get('/admin/invitations')->assertOk()->assertSee('/invitations/'.$inv->id.'/qr', false)->assertSee('Imprimer les cartes QR');
    }
}
