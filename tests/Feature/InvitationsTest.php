<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Invitation;
use App\Models\Participant;
use App\Services\AttemptService;
use App\Services\InvitationService;

class InvitationsTest extends QcmTestCase
{
    public function test_code_format_and_normalization(): void
    {
        $code = InvitationService::generateCode();
        $this->assertMatchesRegularExpression('/^[A-HJKMNP-Z2-9]{5}-[A-HJKMNP-Z2-9]{5}$/', $code); // jamais 0/O/1/I/L
        $this->assertSame($code, InvitationService::normalize(strtolower(str_replace('-', ' ', ' '.$code.' '))));
        $this->assertNull(InvitationService::normalize('court'));
        $this->assertNull(InvitationService::normalize(''));
        $this->assertNull(InvitationService::normalize(null));
    }

    public function test_admin_creates_an_invitation_with_a_unique_code(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/invitations', ['nom' => 'Sidibé', 'prenom' => 'adama', 'type' => 'approfondie'])->assertRedirect(route('admin.invitations'));

        $inv = Invitation::firstOrFail();
        $this->assertSame(TestType::Approfondie, $inv->type);
        $this->assertSame('SIDIBE', $inv->participant->nom);
        $this->assertSame('Adama', $inv->participant->prenom);
        $this->assertNotNull($inv->created_by);
        $this->assertSame(Invitation::PENDING, $inv->status());

        $this->get('/admin/invitations')->assertOk()->assertSee($inv->code)->assertSee('Adama');
    }

    public function test_creation_is_validated_and_training_has_no_invitation(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/invitations', ['nom' => '', 'prenom' => 'A', 'type' => 'normale'])->assertSessionHasErrors('nom');
        $this->post('/admin/invitations', ['nom' => 'A', 'prenom' => '', 'type' => 'normale'])->assertSessionHasErrors('prenom');
        $this->post('/admin/invitations', ['nom' => 'A', 'prenom' => 'B', 'type' => 'entrainement'])->assertSessionHasErrors('type');
        $this->post('/admin/invitations', ['nom' => 'A', 'prenom' => 'B', 'type' => 'zzz'])->assertSessionHasErrors('type');
        $this->assertSame(0, Invitation::count());
    }

    public function test_duplicate_pending_invitation_for_same_candidate_and_type_is_refused(): void
    {
        $this->actingAs($this->admin());
        $first = $this->invite('Sidibé', 'Adama', 'normale');

        $this->post('/admin/invitations', ['nom' => 'sidibe', 'prenom' => 'ADAMA', 'type' => 'normale'])->assertSessionHasErrors('nom');
        $this->assertSame(1, Invitation::count());
        $this->assertStringContainsString($first->code, session('errors')->first('nom'));

        // autre type, ou autre candidat : autorisé
        $this->post('/admin/invitations', ['nom' => 'Sidibé', 'prenom' => 'Adama', 'type' => 'approfondie'])->assertSessionHasNoErrors();
        $this->post('/admin/invitations', ['nom' => 'Diallo', 'prenom' => 'Fatou', 'type' => 'normale'])->assertSessionHasNoErrors();
        $this->assertSame(3, Invitation::count());
    }

    public function test_batch_creation_reports_skipped_lines(): void
    {
        $this->actingAs($this->admin());
        $this->invite('Existant', 'Déjà', 'normale');

        $lines = "SIDIBE;Adama\nDIALLO, Fatou\nNDIAYE Moussa\n\nSEULNOM\nExistant;Déjà\n";
        $this->post('/admin/invitations/batch', ['lines' => $lines, 'type' => 'normale'])->assertRedirect()->assertSessionHas('skipped');

        $this->assertSame(4, Invitation::count()); // 1 existante + 3 créées
        $this->assertSame(3, Invitation::whereHas('participant', fn ($p) => $p->whereIn('nom', ['SIDIBE', 'DIALLO', 'NDIAYE']))->count());
        $this->assertCount(2, session('skipped'));
        $this->post('/admin/invitations/batch', ['lines' => '', 'type' => 'normale'])->assertSessionHasErrors('lines');
    }

    public function test_status_lifecycle_and_filters(): void
    {
        $this->actingAs($this->admin());
        $pending = $this->invite('Pending', 'P');
        $running = $this->invite('Running', 'R');
        $done = $this->invite('Done', 'D');
        $revoked = $this->invite('Revoked', 'V');

        $this->startEvaluation($running->code);
        $this->startEvaluation($done->code);
        app(AttemptService::class)->submit($done->fresh()->attempt, 'manuel');
        $this->post("/admin/invitations/{$revoked->id}/revoke")->assertRedirect();

        $this->assertSame(Invitation::PENDING, $pending->fresh()->status());
        $this->assertSame(Invitation::IN_PROGRESS, $running->fresh()->status());
        $this->assertSame(Invitation::USED, $done->fresh()->status());
        $this->assertSame(Invitation::REVOKED, $revoked->fresh()->status());

        $this->get('/admin/invitations?status=en_attente')->assertSee('PENDING')->assertDontSee('RUNNING')->assertDontSee('DONE')->assertDontSee('REVOKED');
        $this->get('/admin/invitations?status=en_cours')->assertSee('RUNNING')->assertDontSee('PENDING');
        $this->get('/admin/invitations?status=utilisee')->assertSee('DONE')->assertDontSee('PENDING');
        $this->get('/admin/invitations?status=annulee')->assertSee('REVOKED')->assertDontSee('PENDING');
        $this->get('/admin/invitations?q='.urlencode($pending->code))->assertSee('PENDING')->assertDontSee('RUNNING');
        $this->get('/admin/invitations?q=done')->assertSee('DONE')->assertDontSee('PENDING');
        $this->get('/admin/invitations?type=approfondie')->assertOk()->assertDontSee('PENDING');
    }

    public function test_revoke_and_delete_rules(): void
    {
        $this->actingAs($this->admin());
        $inv = $this->invite();
        $this->post("/admin/invitations/{$inv->id}/revoke")->assertRedirect();
        $this->startEvaluation($inv->code)->assertSessionHasErrors('code'); // annulée : refusée
        $this->assertSame(0, Attempt::count());

        // supprimer : seulement sans tentative
        $this->delete("/admin/invitations/{$inv->id}")->assertRedirect();
        $this->assertSame(0, Invitation::count());

        $used = $this->invite('Used', 'U');
        $this->startEvaluation($used->code);
        app(AttemptService::class)->submit($used->fresh()->attempt, 'manuel');
        $this->delete("/admin/invitations/{$used->id}")->assertRedirect();
        $this->assertSame(1, Invitation::count()); // non supprimée
        $this->post("/admin/invitations/{$used->id}/revoke")->assertRedirect();
        $this->assertNull($used->fresh()->revoked_at); // une convocation utilisée ne s'annule pas
    }

    public function test_new_invitation_from_a_result_reuses_the_participant(): void
    {
        $this->actingAs($this->admin());
        $this->startAttempt('Sidibé', 'Adama', 'normale');
        $a = app(AttemptService::class)->submit(Attempt::firstOrFail(), 'manuel');

        $this->get('/admin/results')->assertOk()->assertSee('Nouvelle convocation');
        $this->post("/admin/results/{$a->id}/reinvite")->assertRedirect();
        $new = Invitation::latest('id')->firstOrFail();
        $this->assertSame([$a->participant_id, TestType::Normale, Invitation::PENDING], [$new->participant_id, $new->type, $new->status()]);

        // une seconde demande tombe sur la convocation déjà en attente : pas de doublon
        $this->post("/admin/results/{$a->id}/reinvite")->assertRedirect(route('admin.invitations'))->assertSessionHasErrors('nom');
        $this->assertSame(2, Invitation::count()); // l'ancienne (utilisée) + la nouvelle, pas de doublon

        // le candidat repasse avec le nouveau code : tentative n° 2
        $this->flushSession();
        $this->startEvaluation($new->code)->assertRedirect();
        $this->assertSame(2, Attempt::latest('id')->first()->number);
        $this->assertSame(1, Participant::count());
    }

    public function test_training_attempts_have_no_new_invitation_action(): void
    {
        $this->actingAs($this->admin());
        $this->startTraining();
        $a = app(AttemptService::class)->submit(Attempt::firstOrFail(), 'manuel');
        $this->post("/admin/results/{$a->id}/reinvite")->assertNotFound();
    }

    public function test_invitation_codes_are_not_exposed_to_candidates_or_guests(): void
    {
        $inv = $this->invite();
        $this->get('/')->assertDontSee($inv->code);
        $this->get('/admin/invitations')->assertRedirect(route('admin.login'));
        $this->startEvaluation($inv->code);
        $this->get(route('attempt.show', Attempt::firstOrFail()->token))->assertDontSee($inv->code);
    }
}
