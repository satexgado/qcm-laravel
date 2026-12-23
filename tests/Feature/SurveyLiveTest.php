<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Services\LiveChannel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Bloc 5 : session en direct (actions de l'animateur, état versionné, relevés, projection). */
class SurveyLiveTest extends SurveyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    private function direct(array $over = []): Survey
    {
        return $this->makeSurvey($over + ['mode' => 'direct', 'status' => 'brouillon', 'opened_at' => null, 'qa_enabled' => true]);
    }

    private function act(Survey $s, string $action, array $extra = [])
    {
        return $this->postJson("/admin/surveys/{$s->id}/live", ['action' => $action] + $extra);
    }

    private function started(): Survey
    {
        $s = $this->direct();
        $this->act($s, 'start')->assertOk();

        return $s->refresh();
    }

    public function test_demarrer_exige_des_questions_et_une_session_en_direct(): void
    {
        $empty = Survey::create(['title' => 'Vide', 'mode' => 'direct']);
        $this->act($empty, 'start')->assertStatus(422)->assertJsonPath('reason', 'vide');

        $quest = $this->makeSurvey(['status' => 'brouillon']);
        $this->act($quest, 'start')->assertStatus(409)->assertJsonPath('reason', 'mode');
        $this->get("/admin/surveys/{$quest->id}/pilot")->assertNotFound();
        $this->get("/admin/surveys/{$quest->id}/screen")->assertNotFound();

        $s = $this->direct();
        $this->act($s, 'start')->assertOk()->assertJsonPath('survey.status', 'ouvert');
        $this->assertNotNull($s->fresh()->opened_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'survey_live_started']);
    }

    public function test_on_ne_rejoint_la_session_qu_apres_son_demarrage(): void
    {
        $s = $this->direct();
        $this->phone($this->token())->postJson("/s/{$s->join_code}/join")->assertStatus(409);

        $this->act($s, 'start')->assertOk();
        $this->joinAs($s);
    }

    public function test_sans_question_ouverte_le_telephone_ne_recoit_aucune_question(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);

        $this->stateAs($s, $tok)->assertOk()->assertJsonPath('items', [])->assertJsonPath('current', null);
    }

    public function test_ouvrir_une_question_ne_montre_qu_elle_et_ferme_la_precedente(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $q0 = $this->item($s, 0);
        $q1 = $this->item($s, 1);

        $this->act($s, 'open_item', ['item_id' => $q0->id])->assertOk()->assertJsonPath('current.id', $q0->id)->assertJsonPath('current.status', 'ouverte');
        $st = $this->stateAs($s, $tok)->assertOk();
        $st->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $q0->id)->assertJsonPath('current', $q0->id);
        $this->assertStringNotContainsString('Sujets utiles', $st->getContent(), 'les autres questions restent secrètes');

        $this->act($s, 'open_item', ['item_id' => $q1->id])->assertOk();
        $this->assertSame('fermee', $q0->fresh()->status);
        $this->assertSame('ouverte', $q1->fresh()->status);
        $this->assertSame(1, $s->items()->where('status', 'ouverte')->count(), 'une seule question ouverte à la fois');
    }

    public function test_on_ne_peut_repondre_qu_a_la_question_ouverte(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $q0 = $this->item($s, 0);
        $q1 = $this->item($s, 1);
        $pick = fn ($q) => ['options' => [$q->options[0]->id]];

        $this->answerAs($s, $tok, $q0->id, $pick($q0))->assertStatus(409)->assertJsonPath('reason', 'question_fermee');   // rien d'ouvert
        $this->act($s, 'open_item', ['item_id' => $q0->id]);
        $this->answerAs($s, $tok, $q1->id, $pick($q1))->assertStatus(409);                                                  // une autre question
        $this->answerAs($s, $tok, $q0->id, $pick($q0))->assertOk();

        $this->act($s, 'close_item')->assertOk()->assertJsonPath('current.status', 'fermee');
        $this->answerAs($s, $tok, $q0->id, ['options' => [$q0->options[1]->id]])->assertStatus(409)->assertJsonPath('reason', 'question_fermee');
        $this->assertSame($q0->options[0]->id, DB::table('survey_response_values')->value('option_id'), 'la réponse donnée avant la fermeture est conservée');
    }

    public function test_question_suivante_parcourt_les_questions_puis_s_arrete(): void
    {
        $s = $this->started();

        for ($i = 0; $i < 5; $i++) {
            $this->act($s, 'next')->assertOk()->assertJsonPath('current.id', $this->item($s, $i)->id);
        }
        $this->act($s, 'next')->assertStatus(409)->assertJsonPath('reason', 'fin');
    }

    public function test_la_version_avance_avec_l_animateur_et_le_telephone_recoit_204_sinon(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $v0 = $this->stateAs($s, $tok)->json('version');

        $this->stateAs($s, $tok, $v0)->assertNoContent();

        $this->act($s, 'open_item', ['item_id' => $this->item($s, 0)->id]);
        $v1 = $this->stateAs($s, $tok, $v0)->assertOk()->json('version');
        $this->assertNotSame($v0, $v1);
        $this->assertGreaterThan(0, $s->fresh()->state_rev);
        $this->stateAs($s, $tok, $v1)->assertNoContent();
    }

    public function test_les_reponses_d_autrui_ne_forcent_pas_de_rechargement_tant_que_les_resultats_sont_caches(): void
    {
        $s = $this->started();
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);
        $q = $this->item($s, 0);
        $this->act($s, 'open_item', ['item_id' => $q->id]);
        $v = $this->stateAs($s, $a)->json('version');

        $this->answerAs($s, $b, $q->id, ['options' => [$q->options[0]->id]])->assertOk();
        Cache::forget("survey:{$s->id}:snap");

        $this->stateAs($s, $a, $v)->assertNoContent();
    }

    public function test_les_resultats_n_apparaissent_qu_apres_l_action_de_l_animateur(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $q = $this->item($s, 0);
        $this->act($s, 'open_item', ['item_id' => $q->id]);
        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[1]->id]])->assertOk();

        $this->assertSame([], $this->stateAs($s, $tok)->json('results'));
        $this->assertStringNotContainsString('"pct"', $this->stateAs($s, $tok)->getContent());

        $this->act($s, 'show_results')->assertOk();
        $res = $this->stateAs($s, $tok)->assertOk()->json('results');
        $this->assertSame(100, $res[$q->id]['options'][1]['pct']);
        $this->assertSame(1, $res[$q->id]['n']);

        // un 2e participant répond : les compteurs suivent dès que le calcul de l'état est rafraîchi (au plus 1 s)
        $other = $this->joinAs($s);
        $this->answerAs($s, $other, $q->id, ['options' => [$q->options[0]->id]])->assertOk();
        Cache::forget("survey:{$s->id}:snap");
        $this->assertSame(2, $this->stateAs($s, $tok)->json('results')[$q->id]['n']);

        $this->act($s, 'hide_results')->assertOk();
        $this->assertSame([], $this->stateAs($s, $tok)->json('results'));
    }

    public function test_les_textes_libres_ne_sont_jamais_envoyes_aux_telephones_meme_resultats_affiches(): void
    {
        $s = $this->started();
        $a = $this->joinAs($s);
        $q = $this->item($s, 3);
        $this->act($s, 'open_item', ['item_id' => $q->id]);
        $this->answerAs($s, $a, $q->id, ['text' => 'Réponse confidentielle'])->assertOk();
        $this->act($s, 'show_results')->assertOk();

        $this->assertStringNotContainsString('confidentielle', $this->stateAs($s, $this->joinAs($s))->getContent());
    }

    public function test_terminer_ferme_tout_et_verrouille_les_questions_du_public(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $this->act($s, 'next');

        $this->act($s, 'end')->assertOk()->assertJsonPath('survey.status', 'ferme')->assertJsonPath('survey.qa_locked', true);

        $this->assertSame(0, $s->items()->where('status', 'ouverte')->count());
        $this->phone($this->token())->postJson("/s/{$s->join_code}/join")->assertStatus(409);
        $this->stateAs($s, $tok)->assertOk()->assertJsonPath('survey.status', 'ferme');
        $this->assertDatabaseHas('audit_logs', ['action' => 'survey_live_ended']);

        $this->act($s, 'start')->assertOk();   // reprise possible
        $this->assertSame('ouvert', $s->fresh()->status);
    }

    public function test_les_actions_de_l_animateur_exigent_la_connexion_et_le_pc_serveur(): void
    {
        $s = $this->started();
        $qa = \App\Models\QaQuestion::create(['survey_id' => $s->id, 'text' => 'Une question ?']);
        $urls = [['post', "/admin/surveys/{$s->id}/live", ['action' => 'end']], ['post', "/admin/surveys/{$s->id}/qa/{$qa->id}", ['action' => 'hide']],
            ['get', "/admin/surveys/{$s->id}/live-data", []], ['get', "/admin/surveys/{$s->id}/pilot", []], ['get', "/admin/surveys/{$s->id}/screen", []]];

        // un téléphone du réseau : refusé avant toute vérification
        foreach ($urls as [$m, $u, $body]) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.23'])->{$m}($u, $body)->assertForbidden();
        }
        // le PC serveur, mais sans être connecté : renvoyé vers la connexion, rien n'est exécuté
        Auth::logout();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        foreach ($urls as [$m, $u, $body]) {
            $this->{$m}($u, $body)->assertRedirect();
        }
        $this->assertSame('ouvert', $s->fresh()->status);
        $this->assertSame('publiee', $qa->fresh()->status);
    }

    public function test_pilotage_et_projection_s_affichent_avec_le_code_et_le_lien(): void
    {
        $s = $this->started();
        $this->act($s, 'next');

        $this->get("/admin/surveys/{$s->id}/pilot")->assertOk()->assertSee($s->join_code)->assertSee('Question en cours');
        $this->get("/admin/surveys/{$s->id}/screen")->assertOk()->assertSee($s->join_code)->assertSee('Rejoignez sur votre téléphone');
        $this->getJson("/admin/surveys/{$s->id}/live-data")->assertOk()->assertHeader('Cache-Control')->assertJsonPath('current.id', $this->item($s, 0)->id)
            ->assertJsonStructure(['rev', 'respondents', 'poll', 'items', 'qa', 'results']);
    }

    public function test_l_intervalle_de_releve_est_fixe_par_le_serveur_selon_l_effectif(): void
    {
        $live = app(LiveChannel::class);
        $s = $this->started();

        $this->assertSame(6, $live->pollSeconds($s, 10), 'en attente, peu de monde');
        $this->assertSame(8, $live->pollSeconds($s, 100));
        $this->assertSame(10, $live->pollSeconds($s, 200));

        $this->act($s, 'next');
        $s->refresh();
        $this->assertSame(3, $live->pollSeconds($s, 10), 'question ouverte, peu de monde');
        $this->assertSame(5, $live->pollSeconds($s, 100));
        $this->assertSame(6, $live->pollSeconds($s, 200));

        $this->assertSame(30, $live->pollSeconds($this->makeSurvey(), 200), 'questionnaire : un changement de statut suffit');
    }

    public function test_un_releve_sans_changement_ne_coute_que_deux_ou_trois_lectures_et_aucune_ecriture(): void
    {
        $s = $this->started();
        $tok = $this->joinAs($s);
        $v = $this->stateAs($s, $tok)->json('version');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->stateAs($s, $tok, $v)->assertNoContent();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(4, count($queries), implode("\n", $queries));
        foreach ($queries as $q) {
            $this->assertMatchesRegularExpression('/^\s*select/i', $q, 'un relevé ne doit rien écrire');
        }
    }

    public function test_tous_les_telephones_partagent_un_seul_calcul_d_etat(): void
    {
        $s = $this->started();
        $tokens = array_map(fn () => $this->joinAs($s), range(1, 12));
        Cache::forget("survey:{$s->id}:snap");
        $this->stateAs($s, $tokens[0])->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        foreach (array_slice($tokens, 1) as $t) {
            $this->stateAs($s, $t, 'x')->assertOk();
        }
        $selects = array_filter(array_column(DB::getQueryLog(), 'query'), fn ($q) => str_contains($q, 'survey_items') || str_contains($q, 'qa_questions'));
        DB::disableQueryLog();

        $this->assertSame([], array_values($selects), 'l\'état public vient du cache : aucune relecture des questions pour les 11 autres téléphones');
    }
}
