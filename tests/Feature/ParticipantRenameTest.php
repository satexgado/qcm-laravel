<?php

namespace Tests\Feature;

use App\Models\Participant;
use App\Services\InvitationService;
use Illuminate\Support\Facades\DB;

/** Correction du nom / prénom d'un candidat depuis l'interface formateur. */
class ParticipantRenameTest extends QcmTestCase
{
    private function rename(Participant $p, string $nom, string $prenom)
    {
        return $this->put("/admin/participants/{$p->id}", ['nom' => $nom, 'prenom' => $prenom, 'rename_id' => $p->id]);
    }

    public function test_renaming_updates_every_screen_and_normalises(): void
    {
        $inv = $this->invite('Sidibe', 'adama');
        $this->actingAs($this->admin());

        $this->rename($inv->participant, 'Traoré', 'aïssata-marie')->assertRedirect()->assertSessionHas('status');

        $p = $inv->participant->fresh();
        $this->assertSame('TRAORE', $p->nom);
        $this->assertSame('Aïssata-Marie', $p->prenom);
        $this->assertSame('TRAORE|AISSATA-MARIE', $p->key);

        $this->get('/admin/invitations')->assertOk()->assertSee('Aïssata-Marie TRAORE');
        $this->assertSame('Aïssata-Marie TRAORE', $inv->fresh()->participant->fullName());
    }

    public function test_the_attempt_follows_the_new_name_and_the_search_uses_it(): void
    {
        $this->configureType(\App\Enums\TestType::Normale, 4, 10, 50);
        $this->startAttempt('Sidibé', 'Adama');
        $attempt = \App\Models\Attempt::firstOrFail();
        $this->actingAs($this->admin());

        $this->rename($attempt->participant, 'Konaté', 'Fanta');

        $this->get('/admin/results?q=konate')->assertOk()->assertSee('KONATE')->assertSee('Fanta');
        $this->get('/admin/results?q=sidibe')->assertOk()->assertDontSee('SIDIBE');
        $this->get("/admin/results/{$attempt->id}")->assertOk()->assertSee('Fanta KONATE')->assertSee('✎ Nom');
    }

    public function test_a_new_invitation_with_the_new_name_reuses_the_same_record(): void
    {
        $inv = $this->invite('Sidibé', 'Adama');
        $this->actingAs($this->admin());
        $this->rename($inv->participant, 'Konaté', 'Fanta');

        $again = app(InvitationService::class)->create('KONATE', 'fanta', \App\Enums\TestType::Approfondie);
        $this->assertSame($inv->participant_id, $again->participant_id);
        $this->assertSame(1, Participant::count());
    }

    public function test_a_duplicate_name_is_refused_and_nothing_changes(): void
    {
        $a = $this->invite('Sidibé', 'Adama');
        $b = $this->invite('Konaté', 'Fanta');
        $this->actingAs($this->admin());

        $this->rename($b->participant, 'sidibe', 'ADAMA')->assertSessionHasErrors('nom');
        $this->assertSame('KONATE|FANTA', $b->participant->fresh()->key);
        $this->assertSame('SIDIBE|ADAMA', $a->participant->fresh()->key);
    }

    public function test_renaming_to_a_spelling_variant_of_itself_is_allowed(): void
    {
        $inv = $this->invite('Sidibé', 'Adama');
        $this->actingAs($this->admin());

        $this->rename($inv->participant, 'SIDIBÉ', 'adama')->assertSessionHasNoErrors();
        $this->assertSame('Adama', $inv->participant->fresh()->prenom);
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'participant_renamed')->count(), 'aucun changement réel : pas de ligne de journal');
    }

    public function test_validation_rejects_empty_and_too_long_names(): void
    {
        $inv = $this->invite();
        $this->actingAs($this->admin());

        $this->rename($inv->participant, '', 'Adama')->assertSessionHasErrors('nom');
        $this->rename($inv->participant, 'Sidibé', '')->assertSessionHasErrors('prenom');
        $this->rename($inv->participant, str_repeat('a', 81), 'Adama')->assertSessionHasErrors('nom');
        $this->assertSame('SIDIBE|ADAMA', $inv->participant->fresh()->key);
    }

    public function test_the_change_is_written_to_the_audit_journal(): void
    {
        $inv = $this->invite('Sidibé', 'Adama');
        $this->actingAs($this->admin());
        $this->rename($inv->participant, 'Konaté', 'Fanta');

        $row = DB::table('audit_logs')->where('action', 'participant_renamed')->first();
        $this->assertNotNull($row);
        $this->assertSame('Fanta KONATE', $row->subject);
        $this->assertStringContainsString('Adama SIDIBE', $row->details);
    }

    public function test_it_requires_an_admin_session(): void
    {
        $inv = $this->invite();

        $this->rename($inv->participant, 'Pirate', 'Zed')->assertRedirect();
        $this->assertSame('SIDIBE|ADAMA', $inv->participant->fresh()->key);
    }

    public function test_the_form_shows_the_error_next_to_the_candidate(): void
    {
        $a = $this->invite('Sidibé', 'Adama');
        $b = $this->invite('Konaté', 'Fanta');
        $this->actingAs($this->admin());

        $this->from('/admin/invitations')->put("/admin/participants/{$b->participant_id}", ['nom' => 'Sidibé', 'prenom' => 'Adama', 'rename_id' => $b->participant_id]);
        $this->followingRedirects()->get('/admin/invitations')->assertSee('existe déjà');
    }
}
