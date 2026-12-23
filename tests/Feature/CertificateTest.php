<?php

namespace Tests\Feature;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Setting;
use App\Models\User;
use App\Services\CertificatePdf;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;

class CertificateTest extends QcmTestCase
{
    private function attempt(array $over = [], bool $person = true): Attempt
    {
        $pid = $person ? DB::table('participants')->insertGetId(['key' => 'K'.uniqid(), 'nom' => 'SIDIBÉ', 'prenom' => 'Vanessa', 'created_at' => now(), 'updated_at' => now()]) : null;

        return Attempt::create($over + ['token' => strtoupper(substr(md5(uniqid('', true)), 0, 26)), 'participant_id' => $pid, 'type' => 'normale', 'number' => 1,
            'started_at' => '2026-11-11 13:00:00', 'ended_at' => '2026-11-11 13:20:00', 'deadline_at' => '2026-11-11 13:30:00', 'status' => Attempt::DONE,
            'limit_min' => 30, 'score' => 19, 'total' => 30, 'pct' => 63, 'threshold' => 60, 'admis' => true, 'leave_count' => 4, 'away_seconds' => 77]);
    }

    public function test_le_formateur_telecharge_l_attestation_d_un_admis(): void
    {
        $a = $this->attempt();
        $this->actingAs(User::factory()->create());

        $r = $this->get("/admin/results/{$a->id}/attestation")->assertOk()->assertHeader('content-type', 'application/pdf');

        $this->assertStringContainsString('Attestation_SIDIBE_VANESSA.pdf', $r->headers->get('content-disposition'));
        $this->get('/admin/results')->assertSee("results/{$a->id}/attestation", false);
        $this->get("/admin/results/{$a->id}")->assertSee('Attestation de réussite');
    }

    public function test_le_document_tient_sur_une_page_sans_note_ni_suivi(): void
    {
        Setting::set('certificate.signer_name', 'Awa Ndiaye');
        Setting::set('certificate.signer_title', 'Directrice de la formation');
        $a = $this->attempt();
        $a->participant->update(['prenom' => trim(str_repeat('Marie-Françoise ', 4))]);

        $html = view('pdf.certificate', app(CertificatePdf::class)->data($a->refresh()))->render();

        foreach (['SIDIBÉ', 'évaluation normale', '11 novembre 2026', 'Awa Ndiaye'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $text = strip_tags(preg_replace('#<style>.*?</style>#s', '', $html));
        foreach (['19', '63', '%', '77', 'Sortie', 'Score', 'Tentative'] as $internal) {
            $this->assertStringNotContainsString($internal, $text, $internal);
        }

        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');
        $pdf->output();
        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }

    public function test_refus_pour_un_echec_un_entrainement_un_anonyme_ou_un_test_en_cours(): void
    {
        $this->actingAs(User::factory()->create());

        foreach ([
            $this->attempt(['admis' => false]),
            $this->attempt(['type' => 'entrainement']),
            $this->attempt(person: false),
            $this->attempt(['status' => Attempt::OPEN]),
        ] as $a) {
            $this->get("/admin/results/{$a->id}/attestation")->assertNotFound();
        }
    }

    public function test_un_visiteur_non_connecte_n_obtient_rien(): void
    {
        $this->get('/admin/results/'.$this->attempt()->id.'/attestation')->assertRedirect('/admin/login');
    }

    public function test_le_signataire_se_regle_dans_les_reglages(): void
    {
        $this->actingAs(User::factory()->create());
        $types = [];
        foreach (TestType::cases() as $t) {
            $types[$t->value] = ['questions' => 1, 'duration' => 10, 'threshold' => 50];
        }

        $this->post('/admin/settings', ['title' => 'T', 'types' => $types, 'signer_name' => '  Awa Ndiaye ', 'signer_title' => ''])->assertSessionHasNoErrors();

        $this->assertSame('Awa Ndiaye', Setting::get('certificate.signer_name'));
        $this->assertNull(Setting::get('certificate.signer_title'));
        $this->get('/admin/settings')->assertSee('Awa Ndiaye');
    }
}
