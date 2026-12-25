<?php

namespace Tests\Feature;

use App\Exports\SurveyExport;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyResponse;
use Illuminate\Support\Facades\DB;

/** Bloc 2 : éditeur du formateur (création, règles d'intégrité, ouverture, duplication, archivage, suppression). */
class SurveyAdminTest extends SurveyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    private function payload(array $over = []): array
    {
        return $over + ['title' => 'Avis sur la formation', 'mode' => 'questionnaire', 'anonymity' => 'anonyme', 'results_policy' => 'animateur', 'qa_moderation' => 'directe',
            'items' => [
                ['type' => 'choix_unique', 'text' => 'Rythme ?', 'required' => '1', 'options' => ['Lent', 'Bon', 'Rapide']],
                ['type' => 'echelle', 'text' => 'Satisfaction ?', 'required' => '0', 'low_label' => 'Bof', 'high_label' => 'Top'],
                ['type' => 'texte', 'text' => 'Commentaire ?'],
            ]];
    }

    public function test_creer_un_sondage_complet(): void
    {
        $r = $this->post('/admin/surveys', $this->payload());

        $s = Survey::firstOrFail();
        $r->assertRedirect(route('admin.surveys.edit', $s));
        $this->assertSame('brouillon', $s->status);
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{6}$/', $s->join_code);
        $this->assertSame(3, $s->items()->count());
        $this->assertSame(['Lent', 'Bon', 'Rapide'], $this->item($s, 0)->options->pluck('label')->all());
        $this->assertTrue($this->item($s, 0)->required);
        $this->assertSame(['low_label' => 'Bof', 'high_label' => 'Top'], $this->item($s, 1)->config);
        $this->assertDatabaseHas('audit_logs', ['action' => 'survey_created']);
    }

    public function test_les_pages_de_l_editeur_s_affichent(): void
    {
        $s = $this->makeSurvey();
        $this->get('/admin/surveys')->assertOk()->assertSee('Sondage test')->assertSee($s->join_code);
        $this->get('/admin/surveys/create')->assertOk()->assertSee('Nouveau sondage');
        $this->get("/admin/surveys/{$s->id}/edit")->assertOk()->assertSee('Rythme ?')->assertSee('Modifier le sondage');
        $this->get('/admin/surveys?q=zzz')->assertOk()->assertDontSee('Sondage test');
        $this->get('/admin/surveys?mode=direct')->assertOk()->assertDontSee($s->join_code);
    }

    public function test_une_question_a_choix_exige_deux_choix_et_le_titre_est_obligatoire(): void
    {
        $bad = $this->payload(['items' => [['type' => 'choix_unique', 'text' => 'Q ?', 'options' => ['Seul', '  ']]]]);
        $this->post('/admin/surveys', $bad)->assertSessionHasErrors('items.0.options');
        $this->post('/admin/surveys', $this->payload(['title' => '']))->assertSessionHasErrors('title');
        $this->post('/admin/surveys', $this->payload(['mode' => 'autre']))->assertSessionHasErrors('mode');
        $this->assertSame(0, Survey::count());
    }

    public function test_le_maximum_de_choix_ne_depasse_pas_le_nombre_de_choix(): void
    {
        $this->post('/admin/surveys', $this->payload(['items' => [['type' => 'choix_multiple', 'text' => 'Q ?', 'options' => ['A', 'B'], 'max_choices' => 9]]]));

        $this->assertSame(2, $this->item(Survey::firstOrFail(), 0)->maxChoices());
    }

    public function test_un_sondage_vierge_peut_etre_retype_et_ses_questions_supprimees(): void
    {
        $s = $this->makeSurvey(['status' => 'brouillon', 'opened_at' => null]);
        $first = $this->item($s, 0);

        $this->put("/admin/surveys/{$s->id}", $this->payload(['mode' => 'direct', 'items' => [
            ['id' => $first->id, 'type' => 'texte', 'text' => 'Devenue libre'],
        ]]))->assertRedirect();

        $s->refresh();
        $this->assertSame('direct', $s->mode);
        $this->assertSame(1, $s->items()->count());
        $this->assertSame('texte', $this->item($s, 0)->type);
        $this->assertSame(0, $this->item($s, 0)->options->count());
    }

    public function test_un_sondage_qui_a_des_reponses_n_accepte_que_texte_ordre_et_ajouts(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $q1 = $this->item($s, 0);
        $this->answerAs($s, $tok, $q1->id, ['options' => [$q1->options[1]->id]])->assertOk();
        $others = $s->items()->where('id', '!=', $q1->id)->pluck('id')->all();

        $this->put("/admin/surveys/{$s->id}", $this->payload(['items' => [
            ['id' => $q1->id, 'type' => 'texte', 'text' => 'Rythme (corrigé) ?', 'options' => ['Tout', 'Autre']],   // type et choix : ignorés
            ['type' => 'echelle', 'text' => 'Nouvelle question'],
        ]]))->assertRedirect();

        $q1->refresh();
        $this->assertSame('Rythme (corrigé) ?', $q1->text);
        $this->assertSame('choix_unique', $q1->type);
        $this->assertSame(['Lent', 'Bon', 'Rapide'], $q1->options()->pluck('label')->all());
        $this->assertSame(1, SurveyResponse::count(), 'la réponse existante est intacte');
        foreach ($others as $id) {
            $this->assertNotNull(SurveyItem::find($id), 'une question absente de l\'envoi n\'est pas supprimée si le sondage a des réponses');
        }
        $this->assertSame(1, $s->items()->where('text', 'Nouvelle question')->value('position'), "l'ordre suit l'envoi : la nouvelle vient en 2e, les autres à la suite");
        $this->assertSame(6, $s->items()->count());
    }

    public function test_mode_et_anonymat_sont_figes_apres_l_ouverture(): void
    {
        $s = $this->makeSurvey(['mode' => 'questionnaire', 'anonymity' => 'anonyme']);

        $this->put("/admin/surveys/{$s->id}", $this->payload(['mode' => 'direct', 'anonymity' => 'nom']))->assertRedirect();

        $s->refresh();
        $this->assertSame('questionnaire', $s->mode);
        $this->assertSame('anonyme', $s->anonymity);
    }

    public function test_les_questions_du_public_n_existent_qu_en_session_en_direct(): void
    {
        $this->post('/admin/surveys', $this->payload(['qa_enabled' => '1']));
        $this->assertFalse(Survey::firstOrFail()->qa_enabled);

        $this->post('/admin/surveys', $this->payload(['mode' => 'direct', 'qa_enabled' => '1']));
        $this->assertTrue(Survey::orderByDesc('id')->firstOrFail()->qa_enabled);
    }

    public function test_ouvrir_exige_une_question_puis_ouvrir_et_fermer(): void
    {
        $empty = Survey::create(['title' => 'Vide']);
        $this->post("/admin/surveys/{$empty->id}/status", ['action' => 'open'])->assertSessionHasErrors('survey');
        $this->assertSame('brouillon', $empty->fresh()->status);

        $s = $this->makeSurvey(['status' => 'brouillon', 'opened_at' => null]);
        $this->post("/admin/surveys/{$s->id}/status", ['action' => 'open'])->assertSessionHas('status');
        $this->assertTrue($s->fresh()->isOpen());
        $this->assertNotNull($s->fresh()->opened_at);

        $this->post("/admin/surveys/{$s->id}/status", ['action' => 'close']);
        $this->assertSame('ferme', $s->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'survey_closed']);
    }

    public function test_dupliquer_cree_un_brouillon_avec_un_nouveau_code_sans_reponses(): void
    {
        $s = $this->makeSurvey(['title' => 'Original']);
        $tok = $this->joinAs($s);
        $this->answerAs($s, $tok, $this->item($s, 0)->id, ['options' => [$this->item($s, 0)->options[0]->id]]);

        $this->post("/admin/surveys/{$s->id}/duplicate")->assertRedirect();

        $copy = Survey::where('id', '!=', $s->id)->firstOrFail();
        $this->assertSame('Original (copie)', $copy->title);
        $this->assertSame('brouillon', $copy->status);
        $this->assertNotSame($s->join_code, $copy->join_code);
        $this->assertSame(5, $copy->items()->count());
        $this->assertSame(3, $this->item($copy, 0)->options->count());
        $this->assertSame(0, $copy->respondents()->count());
        $this->assertSame(1, SurveyResponse::count());
    }

    public function test_archiver_ferme_et_masque_puis_restaurer(): void
    {
        $s = $this->makeSurvey();
        $this->post("/admin/surveys/{$s->id}/archive")->assertRedirect(route('admin.surveys'));

        $s->refresh();
        $this->assertTrue($s->isArchived());
        $this->assertSame('ferme', $s->status);
        $this->get('/admin/surveys')->assertDontSee($s->join_code);
        $this->get('/admin/surveys?archived=1')->assertSee($s->join_code);
        $this->getJson("/s/{$s->join_code}/etat")->assertNotFound();   // un sondage archivé n'est plus joignable
        $this->post("/admin/surveys/{$s->id}/status", ['action' => 'open'])->assertSessionHasErrors('survey');

        $this->post("/admin/surveys/{$s->id}/restore");
        $this->assertFalse($s->fresh()->isArchived());
    }

    public function test_supprimer_un_sondage_vide_puis_un_sondage_avec_reponses(): void
    {
        $empty = $this->makeSurvey(['title' => 'Vide']);
        $this->delete("/admin/surveys/{$empty->id}")->assertRedirect();
        $this->assertNull(Survey::find($empty->id));
        $this->assertSame([], $this->backupSpy->reasons, 'rien à sauvegarder pour un sondage sans réponse');

        $s = $this->makeSurvey(['title' => 'Plein']);
        $this->joinAs($s);

        $this->delete("/admin/surveys/{$s->id}")->assertSessionHasErrors('survey');
        $this->delete("/admin/surveys/{$s->id}", ['word' => 'supprimer'])->assertSessionHasErrors('survey');
        $this->assertNotNull(Survey::find($s->id));

        $this->delete("/admin/surveys/{$s->id}", ['word' => 'SUPPRIMER'])->assertRedirect();
        $this->assertNull(Survey::find($s->id));
        $this->assertSame(['avant-suppression-sondage'], $this->backupSpy->reasons);
        $this->assertSame(0, DB::table('survey_respondents')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'survey_deleted']);
    }

    public function test_mots_masques_enregistres_et_nettoyes(): void
    {
        $this->post('/admin/surveys/words', ['words' => "Gros mot\r\n, spam ;"])->assertSessionHas('status');

        $this->assertSame(['gros mot', 'spam'], \App\Services\SurveyText::bannedWords());
    }

    public function test_les_resultats_les_exports_et_le_pdf_se_generent(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $this->answerAs($s, $tok, $this->item($s, 0)->id, ['options' => [$this->item($s, 0)->options[1]->id]])->assertOk();

        $this->get("/admin/surveys/{$s->id}/results")->assertOk()->assertSee('Rythme ?')->assertSee('100 %');
        $this->get("/admin/surveys/{$s->id}/export.xlsx")->assertOk()->assertDownload();
        $this->get("/admin/surveys/{$s->id}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_l_export_neutralise_les_formules_et_n_expose_aucun_nom_en_anonyme(): void
    {
        $s = $this->makeSurvey(['title' => 'Export', 'anonymity' => 'anonyme']);
        $tok = $this->joinAs($s, null, ['first_name' => 'Intrus']);
        $this->answerAs($s, $tok, $this->item($s, 3)->id, ['text' => '=HYPERLINK("http://x","clic")'])->assertOk();
        $this->answerAs($s, $tok, $this->item($s, 4)->id, ['words' => ['+cmd', 'ok']])->assertOk();

        $sheets = (new SurveyExport($s))->sheets();
        $dump = json_encode(array_map(fn ($sh) => $sh->array(), $sheets), JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString("'=HYPERLINK", $dump, 'formule neutralisée');
        $this->assertStringContainsString("'+cmd", $dump);
        $this->assertStringNotContainsString('Intrus', $dump);
        $perPerson = $sheets[2]->array();
        $this->assertNotContains('Nom', $perPerson[0], 'pas de colonne Nom dans un sondage anonyme');
        $this->assertSame('P1', $perPerson[1][0]);
    }

    public function test_un_sondage_nominatif_exporte_les_noms(): void
    {
        $s = $this->makeSurvey(['anonymity' => 'nom']);
        $this->joinAs($s, null, ['first_name' => 'Awa', 'last_name' => 'Ndiaye']);

        $rows = (new SurveyExport($s))->sheets()[2]->array();

        $this->assertContains('Nom', $rows[0]);
        $this->assertSame('Awa Ndiaye', $rows[1][1]);
    }

    public function test_la_mention_brouillon_ne_s_affiche_que_pour_un_brouillon(): void
    {
        $this->actingAs(\App\Models\User::factory()->create());
        $s = $this->makeSurvey(['status' => \App\Models\Survey::DRAFT]);
        $page = fn () => $this->get("/admin/surveys/{$s->id}/edit")->assertOk();

        $page()->assertSee('reste en brouillon');
        $s->update(['status' => \App\Models\Survey::OPEN]);
        $page()->assertSee('Le sondage est ouvert')->assertDontSee('reste en brouillon');
        $s->update(['status' => \App\Models\Survey::CLOSED]);
        $page()->assertSee('Le sondage est fermé')->assertDontSee('reste en brouillon');
    }

    public function test_le_jeu_de_demonstration_numerote_les_questions_comme_l_editeur(): void
    {
        $this->seed(\Database\Seeders\SurveyDemoSeeder::class);

        foreach (\App\Models\Survey::all() as $survey) {
            $positions = $survey->items()->orderBy('position')->pluck('position')->all();
            $this->assertSame(range(0, count($positions) - 1), $positions, $survey->title);
        }
    }
}
