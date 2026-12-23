<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Survey;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;
use App\Models\SurveyResponseValue;
use App\Services\SurveyResults;
use Illuminate\Support\Facades\DB;

/** Blocs 3 et 4 : parcours du participant (sans session, idempotent, validé côté serveur) et agrégats des résultats. */
class SurveyParticipantTest extends SurveyTestCase
{
    // ------------------------------------------------------------ accès

    public function test_la_page_de_saisie_du_code_et_le_lien_depuis_l_accueil(): void
    {
        $this->get('/')->assertOk()->assertSee('Rejoindre un sondage')->assertSee('Passer mon évaluation');   // le QCM est intact
        $this->get('/s')->assertOk()->assertSee('Code du sondage');
    }

    public function test_saisir_un_code_valide_mene_au_sondage_meme_mal_ecrit(): void
    {
        $s = $this->makeSurvey();
        $typed = strtolower(substr($s->join_code, 0, 3).' - '.substr($s->join_code, 3));

        $this->post('/s', ['code' => $typed])->assertRedirect(route('survey.show', $s->join_code));
        $this->get("/s/{$s->join_code}")->assertOk()->assertSee($s->title);
        $this->get('/s/'.strtolower($s->join_code))->assertOk();
    }

    public function test_un_code_inconnu_est_refuse_et_limite_apres_dix_essais(): void
    {
        $this->post('/s', ['code' => 'ZZZZZZ'])->assertSessionHasErrors('code');
        $this->post('/s', ['code' => 'ABCDE-FGHJK'])->assertSessionHasErrors('code');   // un code de convocation n'ouvre aucun sondage
        for ($i = 0; $i < 10; $i++) {
            $this->post('/s', ['code' => 'ZZZZZ'.$i]);
        }
        $s = $this->makeSurvey();
        $this->post('/s', ['code' => $s->join_code])->assertSessionHasErrors('code');   // même un bon code : essais épuisés
    }

    public function test_une_page_de_sondage_inconnue_ou_archivee_donne_404(): void
    {
        $s = $this->makeSurvey(['archived_at' => now()]);

        $this->get("/s/{$s->join_code}")->assertNotFound();
        $this->get('/s/ZZZZZZ')->assertNotFound();
    }

    public function test_l_api_n_ouvre_aucune_session_ni_cookie(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->token();

        foreach ([
            $this->phone($tok)->getJson("/s/{$s->join_code}/etat"),
            $this->phone($tok)->postJson("/s/{$s->join_code}/join"),
            $this->phone($tok)->putJson("/s/{$s->join_code}/reponse", ['item_id' => $this->item($s, 0)->id, 'options' => []]),
        ] as $r) {
            $this->assertSame([], $r->headers->getCookies());
            $r->assertHeader('Cache-Control');
            $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
        }
    }

    public function test_le_releve_conseille_un_delai_et_ferme_la_connexion(): void
    {
        $s = $this->makeSurvey(['mode' => 'direct']);

        $r = $this->stateAs($s, $this->token());

        $r->assertOk()->assertHeader('X-Poll', '6')->assertHeader('Connection', 'close');   // en attente, peu de monde
    }

    // ------------------------------------------------------------ inscription et anonymat

    public function test_en_mode_anonyme_aucun_nom_n_est_conserve_et_seule_l_empreinte_est_stockee(): void
    {
        $s = $this->makeSurvey(['anonymity' => 'anonyme']);
        $tok = $this->joinAs($s, null, ['first_name' => 'Awa', 'last_name' => 'Ndiaye']);

        $r = SurveyRespondent::firstOrFail();
        $this->assertNull($r->first_name);
        $this->assertNull($r->last_name);
        $this->assertSame(hash('sha256', $tok), $r->device_hash);
        $this->assertSame(0, DB::table('survey_respondents')->where('device_hash', $tok)->count());
    }

    public function test_prenom_facultatif_et_nom_obligatoire(): void
    {
        $first = $this->makeSurvey(['anonymity' => 'prenom']);
        $this->joinAs($first, null, ['first_name' => ' Awa ', 'last_name' => 'Ignoré']);
        $this->assertSame('Awa', SurveyRespondent::firstOrFail()->first_name);
        $this->assertNull(SurveyRespondent::firstOrFail()->last_name);
        $this->joinAs($first);   // sans prénom : accepté

        $full = $this->makeSurvey(['anonymity' => 'nom']);
        $this->phone($this->token())->postJson("/s/{$full->join_code}/join", ['first_name' => 'Awa'])->assertStatus(422)->assertJsonPath('reason', 'nom');
        $this->joinAs($full, null, ['first_name' => 'Awa', 'last_name' => 'Ndiaye']);
        $this->assertSame('Awa Ndiaye', SurveyRespondent::where('survey_id', $full->id)->firstOrFail()->displayName());
    }

    public function test_rejoindre_deux_fois_avec_le_meme_appareil_ne_cree_qu_un_participant(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->token();
        $this->joinAs($s, $tok);
        $this->joinAs($s, $tok);

        $this->assertSame(1, SurveyRespondent::count());
    }

    public function test_un_jeton_mal_forme_ou_inconnu_est_refuse(): void
    {
        $s = $this->makeSurvey();

        $this->phone('court')->postJson("/s/{$s->join_code}/join")->assertStatus(422)->assertJsonPath('reason', 'jeton');
        $this->answerAs($s, $this->token(), $this->item($s, 0)->id, ['options' => []])->assertNotFound()->assertJsonPath('reason', 'non_inscrit');
        $this->assertSame(0, SurveyRespondent::count());
    }

    public function test_on_ne_rejoint_pas_un_sondage_ferme_ou_brouillon(): void
    {
        foreach (['ferme', 'brouillon'] as $st) {
            $s = $this->makeSurvey(['status' => $st]);
            $this->phone($this->token())->postJson("/s/{$s->join_code}/join")->assertStatus(409)->assertJsonPath('reason', 'ferme');
        }
    }

    // ------------------------------------------------------------ réponses

    public function test_repondre_deux_fois_pareil_compte_une_fois_et_modifier_remplace(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $q = $this->item($s, 0);

        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[0]->id]])->assertOk();
        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[0]->id]])->assertOk();   // renvoi après coupure
        $this->assertSame(1, SurveyResponse::count());
        $this->assertSame(1, SurveyResponseValue::count());

        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[2]->id]])->assertOk();
        $this->assertSame(1, SurveyResponse::count());
        $this->assertSame($q->options[2]->id, SurveyResponseValue::firstOrFail()->option_id);

        $this->answerAs($s, $tok, $q->id, ['options' => []])->assertOk();   // effacer
        $this->assertSame(0, SurveyResponse::count());
        $this->assertSame(0, SurveyResponseValue::count());
    }

    public function test_choix_invalides_refuses_cote_serveur(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $single = $this->item($s, 0);
        $multi = $this->item($s, 1);

        $this->answerAs($s, $tok, $single->id, ['options' => [$single->options[0]->id, $single->options[1]->id]])->assertStatus(422)->assertJsonPath('reason', 'trop_de_choix');
        $this->answerAs($s, $tok, $single->id, ['options' => [$multi->options[0]->id]])->assertStatus(422)->assertJsonPath('reason', 'choix');   // option d'une autre question
        $this->answerAs($s, $tok, $multi->id, ['options' => $multi->options->pluck('id')->all()])->assertStatus(422)->assertJsonPath('reason', 'trop_de_choix');   // 3 > 2
        $this->answerAs($s, $tok, $multi->id, ['options' => [$multi->options[0]->id, $multi->options[0]->id, $multi->options[2]->id]])->assertOk();   // doublon ignoré
        $this->assertSame(2, SurveyResponseValue::count());
        $this->answerAs($s, $tok, 999999, ['options' => []])->assertNotFound();
    }

    public function test_une_question_d_un_autre_sondage_est_inaccessible(): void
    {
        $a = $this->makeSurvey();
        $b = $this->makeSurvey();
        $tok = $this->joinAs($a);

        $this->answerAs($a, $tok, $this->item($b, 0)->id, ['options' => []])->assertNotFound()->assertJsonPath('reason', 'question');
    }

    public function test_echelle_texte_et_nuage_de_mots(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);

        foreach ([0, 6, 'x'] as $bad) {
            $this->answerAs($s, $tok, $this->item($s, 2)->id, ['number' => $bad])->assertStatus(422);
        }
        $this->answerAs($s, $tok, $this->item($s, 2)->id, ['number' => '4'])->assertOk();
        $this->assertSame(4, SurveyResponseValue::whereNotNull('number')->firstOrFail()->number);

        $this->answerAs($s, $tok, $this->item($s, 3)->id, ['text' => "  Très\n  bien\x00\x07  ".str_repeat('é', 400)])->assertOk();
        $t = SurveyResponseValue::whereNotNull('text')->whereNull('text_key')->firstOrFail()->text;
        $this->assertSame(280, mb_strlen($t));
        $this->assertStringStartsWith('Très bien', $t);
        $this->assertStringNotContainsString("\x00", $t);

        $this->answerAs($s, $tok, $this->item($s, 4)->id, ['words' => ['École', 'ecole', 'Joie', 'Paix', 'Calme', '   ']])->assertOk();
        $this->assertSame(['École', 'Joie', 'Paix'], SurveyResponseValue::whereNotNull('text_key')->orderBy('id')->pluck('text')->all());   // doublon sans accent, 3 mots au plus
    }

    public function test_le_texte_est_stocke_tel_quel_et_echappe_a_l_affichage(): void
    {
        $s = $this->makeSurvey(['title' => 'Echappement']);
        $tok = $this->joinAs($s);
        $this->answerAs($s, $tok, $this->item($s, 3)->id, ['text' => '<script>alert(1)</script>'])->assertOk();
        $this->actingAs($this->admin());

        $this->get("/admin/surveys/{$s->id}/results")->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_un_mot_masque_rend_la_reponse_invisible_des_resultats(): void
    {
        Setting::set('survey_banned_words', "gros mot\nspam");
        $s = $this->makeSurvey();
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);
        $this->answerAs($s, $a, $this->item($s, 4)->id, ['words' => ['Joie', 'SPAM']])->assertOk();
        $this->answerAs($s, $b, $this->item($s, 4)->id, ['words' => ['Joie']])->assertOk();

        $this->assertTrue(SurveyResponse::whereHas('respondent', fn ($q) => $q->where('device_hash', hash('sha256', $a)))->firstOrFail()->hidden);
        $words = SurveyResults::forItems(collect([$this->item($s, 4)]))[$this->item($s, 4)->id]['words'];
        $this->assertSame([['word' => 'Joie', 'count' => 1]], $words, 'la réponse masquée n\'entre pas dans le nuage');
    }

    // ------------------------------------------------------------ fin du questionnaire

    public function test_les_questions_obligatoires_bloquent_la_fin(): void
    {
        $s = $this->makeSurvey([], [
            ['type' => 'choix_unique', 'text' => 'Obligatoire ?', 'required' => true, 'options' => ['Oui', 'Non']],
            ['type' => 'texte', 'text' => 'Facultatif'],
        ]);
        $tok = $this->joinAs($s);
        $q = $this->item($s, 0);

        $this->phone($tok)->postJson("/s/{$s->join_code}/terminer")->assertStatus(422)->assertJsonPath('reason', 'obligatoires')->assertJsonPath('missing', [$q->id]);

        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[0]->id]])->assertOk();
        $this->phone($tok)->postJson("/s/{$s->join_code}/terminer")->assertOk();
        $this->assertNotNull(SurveyRespondent::firstOrFail()->completed_at);
    }

    public function test_on_ne_repond_plus_une_fois_le_sondage_ferme(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $s->update(['status' => 'ferme']);

        $this->answerAs($s, $tok, $this->item($s, 0)->id, ['options' => []])->assertStatus(409)->assertJsonPath('reason', 'ferme');
        $this->phone($tok)->postJson("/s/{$s->join_code}/terminer")->assertStatus(409);
    }

    // ------------------------------------------------------------ état reçu par un téléphone

    public function test_l_etat_contient_mes_reponses_et_renvoie_204_si_rien_n_a_change(): void
    {
        $s = $this->makeSurvey();
        $tok = $this->joinAs($s);
        $q = $this->item($s, 0);
        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[1]->id]])->assertOk();

        $r = $this->stateAs($s, $tok)->assertOk();
        $r->assertJsonPath('mine.joined', true)->assertJsonPath('mine.answers.'.$q->id.'.options.0', $q->options[1]->id)->assertJsonCount(5, 'items');
        $version = $r->json('version');

        $this->stateAs($s, $tok, $version)->assertNoContent();
        $this->stateAs($s, $tok, 'autre-version')->assertOk();
    }

    public function test_un_appareil_inconnu_recoit_l_etat_public_sans_etre_inscrit(): void
    {
        $s = $this->makeSurvey();

        $this->stateAs($s, $this->token(), 'peu-importe')->assertOk()->assertJsonPath('mine.joined', false);   // jamais de 204 sans inscription
    }

    public function test_aucune_donnee_d_un_autre_participant_ne_fuit(): void
    {
        $s = $this->makeSurvey(['anonymity' => 'nom']);
        $other = $this->joinAs($s, null, ['first_name' => 'Fatou', 'last_name' => 'Secret']);
        $this->answerAs($s, $other, $this->item($s, 3)->id, ['text' => 'Mon avis très privé'])->assertOk();
        $this->answerAs($s, $other, $this->item($s, 0)->id, ['options' => [$this->item($s, 0)->options[0]->id]])->assertOk();
        $me = $this->joinAs($s, null, ['first_name' => 'Moi', 'last_name' => 'Même']);

        $body = $this->stateAs($s, $me)->assertOk()->getContent();

        foreach (['Fatou', 'Secret', 'Mon avis', 'device_hash', hash('sha256', $other), $other] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
        $this->assertStringNotContainsString('survey_respondents', $body);
    }

    public function test_resultats_du_questionnaire_selon_le_reglage_et_jamais_de_texte_libre(): void
    {
        $s = $this->makeSurvey(['results_policy' => 'animateur']);
        $tok = $this->joinAs($s);
        $q = $this->item($s, 0);
        $this->answerAs($s, $tok, $q->id, ['options' => [$q->options[0]->id]]);
        $this->answerAs($s, $tok, $this->item($s, 3)->id, ['text' => 'Texte libre']);

        $this->assertSame([], $this->stateAs($s, $tok)->json('results'));   // « à la fermeture » : rien tant que c'est ouvert
        $s->update(['status' => 'ferme']);
        $res = $this->stateAs($s, $tok)->assertOk()->json('results');
        $this->assertSame(100, $res[$q->id]['options'][0]['pct']);
        $this->assertStringNotContainsString('Texte libre', json_encode($res));

        $s->update(['status' => 'ouvert', 'results_policy' => 'apres_reponse']);
        $this->assertSame([], $this->stateAs($s, $tok)->json('results'));
        $this->phone($tok)->postJson("/s/{$s->join_code}/terminer")->assertOk();
        $this->assertArrayHasKey($q->id, $this->stateAs($s, $tok)->json('results'));

        $s->update(['results_policy' => 'jamais']);
        $this->assertSame([], $this->stateAs($s, $tok)->json('results'));
    }

    // ------------------------------------------------------------ bloc 4 : agrégats exacts

    public function test_agregats_exacts_sur_un_jeu_connu(): void
    {
        $s = $this->makeSurvey(['anonymity' => 'prenom']);
        $q0 = $this->item($s, 0);
        $q1 = $this->item($s, 1);
        $q2 = $this->item($s, 2);
        $q3 = $this->item($s, 3);
        $q4 = $this->item($s, 4);
        $people = [];
        foreach (range(1, 4) as $i) {
            $people[$i] = $this->joinAs($s, null, ['first_name' => "P$i"]);
        }
        // Q1 choix unique : Lent×1, Bon×2, Rapide×1
        foreach ([1 => 0, 2 => 1, 3 => 1, 4 => 2] as $p => $o) {
            $this->answerAs($s, $people[$p], $q0->id, ['options' => [$q0->options[$o]->id]])->assertOk();
        }
        // Q2 choix multiple : P1 {0,1}, P2 {1}, P3 {} (rien)
        $this->answerAs($s, $people[1], $q1->id, ['options' => [$q1->options[0]->id, $q1->options[1]->id]])->assertOk();
        $this->answerAs($s, $people[2], $q1->id, ['options' => [$q1->options[1]->id]])->assertOk();
        // Q3 échelle : 5, 4, 4, 1 → moyenne 3,5
        foreach ([1 => 5, 2 => 4, 3 => 4, 4 => 1] as $p => $n) {
            $this->answerAs($s, $people[$p], $q2->id, ['number' => $n])->assertOk();
        }
        // Q4 texte et Q5 nuage
        $this->answerAs($s, $people[1], $q3->id, ['text' => 'Super'])->assertOk();
        $this->answerAs($s, $people[2], $q4->id, ['words' => ['Joie', 'Paix']])->assertOk();
        $this->answerAs($s, $people[3], $q4->id, ['words' => ['joie']])->assertOk();

        $all = SurveyResults::forSurvey($s);
        $by = collect($all['items'])->keyBy(fn ($r) => $r['item']->id)->map(fn ($r) => $r['result']);

        $this->assertSame(4, $all['respondents']);
        $this->assertSame(4, $by[$q0->id]['n']);
        $this->assertSame([1, 2, 1], array_column($by[$q0->id]['options'], 'count'));
        $this->assertSame([25, 50, 25], array_column($by[$q0->id]['options'], 'pct'));
        $this->assertSame(2, $by[$q1->id]['n']);
        $this->assertSame([1, 2, 0], array_column($by[$q1->id]['options'], 'count'));
        $this->assertSame([50, 100, 0], array_column($by[$q1->id]['options'], 'pct'), 'le pourcentage est celui des répondants (le total peut dépasser 100)');
        $this->assertSame([1, 0, 0, 2, 1], $by[$q2->id]['dist']);
        $this->assertSame(3.5, $by[$q2->id]['avg']);
        $this->assertSame([['word' => 'Joie', 'count' => 2], ['word' => 'Paix', 'count' => 1]], $by[$q4->id]['words']);
        $this->assertSame('Super', $by[$q3->id]['texts'][0]['text']);
        $this->assertSame('P1', $by[$q3->id]['texts'][0]['author'], 'prénom visible du formateur quand le sondage n\'est pas anonyme');
    }

    public function test_sans_reponse_les_agregats_sont_vides_et_sans_division_par_zero(): void
    {
        $s = $this->makeSurvey();

        foreach (SurveyResults::forSurvey($s)['items'] as $row) {
            $this->assertSame(0, $row['result']['n']);
        }
        $scale = collect(SurveyResults::forSurvey($s)['items'])->firstWhere(fn ($r) => $r['item']->type === 'echelle')['result'];
        $this->assertNull($scale['avg']);
    }

    public function test_le_nombre_de_requetes_d_agregat_ne_depend_pas_du_nombre_de_participants(): void
    {
        $s = $this->makeSurvey();
        $count = function () use ($s) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            SurveyResults::forSurvey($s);
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $n;
        };
        $before = $count();
        foreach (range(1, 15) as $_) {
            $t = $this->joinAs($s);
            $this->answerAs($s, $t, $this->item($s, 0)->id, ['options' => [$this->item($s, 0)->options[0]->id]]);
            $this->answerAs($s, $t, $this->item($s, 3)->id, ['text' => 'x']);
        }

        $this->assertSame($before, $count());
    }

    public function test_un_brouillon_ne_revele_ni_ses_questions_ni_ses_choix(): void
    {
        foreach (['questionnaire', 'direct'] as $mode) {
            $s = $this->makeSurvey(['mode' => $mode, 'status' => \App\Models\Survey::DRAFT, 'qa_enabled' => $mode === 'direct']);
            \App\Models\QaQuestion::create(['survey_id' => $s->id, 'text' => 'Question préparée à l\'avance', 'status' => \App\Models\QaQuestion::PUBLISHED]);

            $r = $this->getJson("/s/{$s->join_code}/etat")->assertOk()->assertJsonPath('items', [])->assertJsonPath('qa', []);

            $this->assertStringNotContainsString($this->item($s, 0)->text, $r->getContent(), $mode);
        }
    }

    public function test_les_participations_repetees_depuis_une_meme_adresse_sont_limitees(): void
    {
        config(['qcm.survey_max_per_ip' => 2]);
        $s = $this->makeSurvey();
        $join = fn (string $ip, string $token) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson("/s/{$s->join_code}/join", [], ['X-Device' => $token]);
        $first = $this->token();

        $join('192.168.1.20', $first)->assertOk();
        $join('192.168.1.20', $this->token())->assertOk();
        $join('192.168.1.20', $this->token())->assertStatus(403)->assertJsonPath('reason', 'limite');
        $join('192.168.1.20', $first)->assertOk();                 // un appareil déjà inscrit revient sans limite
        $join('192.168.1.21', $this->token())->assertOk();         // un autre appareil du réseau n'est pas concerné
        $join('127.0.0.1', $this->token())->assertOk();            // ni le PC serveur
        $join('127.0.0.1', $this->token())->assertOk();
        $join('127.0.0.1', $this->token())->assertOk();

        $this->assertStringNotContainsString('192.168.1.20', json_encode(\App\Models\SurveyRespondent::all()->makeVisible('ip_hash')));

        $s->update(['device_limit' => false]);
        $join('192.168.1.20', $this->token())->assertOk();
    }
}
