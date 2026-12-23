<?php

namespace Tests\Feature;

use App\Models\QaQuestion;
use App\Models\QaVote;
use App\Models\Setting;
use App\Models\Survey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Bloc 6 : questions du public (poser, voter, trier, modérer, mettre à l'écran). */
class SurveyQaTest extends SurveyTestCase
{
    private function live(array $over = []): Survey
    {
        return $this->makeSurvey($over + ['mode' => 'direct', 'qa_enabled' => true]);
    }

    private function ask(Survey $s, string $tok, string $text = 'Les supports seront-ils envoyés ?')
    {
        return $this->phone($tok)->postJson("/s/{$s->join_code}/question", ['text' => $text]);
    }

    private function vote(Survey $s, string $tok, int $qaId, bool $on = true)
    {
        return $this->phone($tok)->putJson("/s/{$s->join_code}/question/{$qaId}/vote", ['voted' => $on]);
    }

    private function moderate(Survey $s, QaQuestion $q, string $action)
    {
        return $this->actingAs($this->admin())->postJson("/admin/surveys/{$s->id}/qa/{$q->id}", ['action' => $action]);
    }

    private function publicQa(Survey $s, string $tok): array
    {
        Cache::forget("survey:{$s->id}:snap");

        return $this->stateAs($s, $tok)->assertOk()->json('qa');
    }

    public function test_poser_une_question_la_publie_et_elle_apparait_chez_les_autres(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);

        $this->ask($s, $a)->assertOk()->assertJsonPath('pending', false);

        $qa = $this->publicQa($s, $b);
        $this->assertCount(1, $qa);
        $this->assertSame('Les supports seront-ils envoyés ?', $qa[0]['text']);
        $this->assertSame(0, $qa[0]['votes']);
        $this->assertNull($qa[0]['author'], 'sondage anonyme : pas d\'auteur');
    }

    public function test_l_auteur_n_est_affiche_que_si_le_sondage_n_est_pas_anonyme(): void
    {
        $s = $this->live(['anonymity' => 'nom']);
        $a = $this->joinAs($s, null, ['first_name' => 'Awa', 'last_name' => 'Ndiaye']);

        $this->ask($s, $a)->assertOk();

        $this->assertSame('Awa Ndiaye', $this->publicQa($s, $a)[0]['author']);
    }

    public function test_la_pre_moderation_retient_la_question_jusqu_a_sa_publication(): void
    {
        $s = $this->live(['qa_moderation' => 'pre']);
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);

        $this->ask($s, $a)->assertOk()->assertJsonPath('pending', true);
        $q = QaQuestion::firstOrFail();

        $this->assertSame([], $this->publicQa($s, $b), 'invisible du public tant qu\'elle n\'est pas validée');
        $this->actingAs($this->admin())->getJson("/admin/surveys/{$s->id}/live-data")->assertJsonPath('qa.0.status', 'en_attente');
        $this->vote($s, $b, $q->id)->assertNotFound();   // on ne vote pas pour une question invisible

        $this->moderate($s, $q, 'publish')->assertOk();
        $this->assertCount(1, $this->publicQa($s, $b));
    }

    public function test_un_mot_masque_met_la_question_en_attente_meme_sans_pre_moderation(): void
    {
        Setting::set('survey_banned_words', 'insulte');
        $s = $this->live();
        $a = $this->joinAs($s);

        $this->ask($s, $a, 'Quelle INSULTE est-ce ?')->assertOk()->assertJsonPath('pending', true);
        $this->ask($s, $a, 'Question normale ici')->assertOk()->assertJsonPath('pending', false);

        $this->assertCount(1, $this->publicQa($s, $a));
    }

    public function test_texte_trop_court_et_limite_de_cinq_questions_par_minute(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);

        $this->ask($s, $a, 'ab')->assertStatus(422)->assertJsonPath('reason', 'trop_court');
        for ($i = 1; $i <= 5; $i++) {
            $this->ask($s, $a, "Question numéro $i ?")->assertOk();
        }
        $this->ask($s, $a, 'Une de trop ?')->assertStatus(429)->assertJsonPath('reason', 'trop_vite');
        $this->ask($s, $this->joinAs($s), 'Autre appareil, pas bloqué')->assertOk();   // la limite est par appareil
        $this->assertSame(6, QaQuestion::count());
    }

    public function test_le_texte_est_nettoye_et_borne(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);

        $this->ask($s, $a, "  Bonjour\n\n  à   tous\x00 ".str_repeat('x', 700))->assertOk();

        $t = QaQuestion::firstOrFail()->text;
        $this->assertSame(500, mb_strlen($t));
        $this->assertStringStartsWith('Bonjour à tous', $t);
    }

    public function test_la_qr_n_existe_que_si_elle_est_activee_et_ouverte(): void
    {
        $off = $this->live(['qa_enabled' => false]);
        $this->ask($off, $this->joinAs($off))->assertStatus(409)->assertJsonPath('reason', 'qa_absente');

        $questionnaire = $this->makeSurvey(['qa_enabled' => true]);   // un questionnaire n'a jamais de Q&R, même si le réglage est resté coché
        $this->ask($questionnaire, $this->joinAs($questionnaire))->assertStatus(409)->assertJsonPath('reason', 'qa_absente');

        $s = $this->live();
        $a = $this->joinAs($s);
        $s->update(['qa_locked' => true]);
        $this->ask($s, $a)->assertStatus(409)->assertJsonPath('reason', 'qa_verrouillee');
        $s->update(['qa_locked' => false, 'status' => 'ferme']);
        $this->ask($s, $a)->assertStatus(409)->assertJsonPath('reason', 'ferme');
    }

    public function test_un_vote_par_appareil_idempotent_et_reversible_avec_un_compteur_exact(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);
        $this->ask($s, $a)->assertOk();
        $q = QaQuestion::firstOrFail();

        $this->vote($s, $a, $q->id)->assertOk()->assertJsonPath('votes', 1);
        $this->vote($s, $a, $q->id)->assertOk()->assertJsonPath('votes', 1);   // renvoi : pas de double vote
        $this->vote($s, $b, $q->id)->assertOk()->assertJsonPath('votes', 2);
        $this->vote($s, $a, $q->id, false)->assertOk()->assertJsonPath('votes', 1);
        $this->vote($s, $a, $q->id, false)->assertOk()->assertJsonPath('votes', 1);   // retrait répété : pas de compteur négatif

        $this->assertSame(1, $q->fresh()->votes_count);
        $this->assertSame(QaVote::where('qa_question_id', $q->id)->count(), $q->fresh()->votes_count);
        $this->assertSame([$q->id], $this->stateAs($s, $b)->json('mine.voted'));
        $this->assertSame([], $this->stateAs($s, $a)->json('mine.voted'));
    }

    public function test_le_compteur_de_votes_reste_exact_avec_beaucoup_d_appareils(): void
    {
        $s = $this->live();
        $this->ask($s, $this->joinAs($s))->assertOk();
        $q = QaQuestion::firstOrFail();

        foreach (range(1, 40) as $i) {
            $t = $this->joinAs($s);
            $this->vote($s, $t, $q->id)->assertOk();
            if ($i % 4 === 0) {
                $this->vote($s, $t, $q->id, false)->assertOk();
            }
        }

        $this->assertSame(30, $q->fresh()->votes_count);
        $this->assertSame(30, QaVote::count());
    }

    public function test_pas_de_vote_si_les_questions_sont_fermees_ou_pour_une_question_d_un_autre_sondage(): void
    {
        $s = $this->live();
        $other = $this->live();
        $a = $this->joinAs($s);
        $this->ask($s, $a)->assertOk();
        $q = QaQuestion::firstOrFail();

        $this->vote($other, $this->joinAs($other), $q->id)->assertNotFound();
        $s->update(['qa_locked' => true]);
        $this->vote($s, $a, $q->id)->assertStatus(409);
        $this->assertSame(0, $q->fresh()->votes_count);
    }

    public function test_les_plus_votees_passent_devant_et_les_repondues_en_dernier(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $b = $this->joinAs($s);
        foreach (['Première question ?', 'Deuxième question ?', 'Troisième question ?'] as $t) {
            $this->ask($s, $this->joinAs($s), $t)->assertOk();
        }
        [$q1, $q2, $q3] = QaQuestion::orderBy('id')->get()->all();
        $this->vote($s, $a, $q3->id);
        $this->vote($s, $b, $q3->id);
        $this->vote($s, $a, $q2->id);
        $this->moderate($s, $q3, 'answer')->assertOk();

        $order = array_column($this->publicQa($s, $a), 'text');

        $this->assertSame(['Deuxième question ?', 'Première question ?', 'Troisième question ?'], $order);
        $this->assertTrue($this->publicQa($s, $a)[2]['answered']);
        $this->vote($s, $a, $q3->id, false)->assertNotFound();   // une question répondue n'est plus votable
    }

    public function test_une_seule_question_a_l_ecran_a_la_fois(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $this->ask($s, $a, 'Première question ?');
        $this->ask($s, $a, 'Deuxième question ?');
        [$q1, $q2] = QaQuestion::orderBy('id')->get()->all();

        $this->moderate($s, $q1, 'screen')->assertOk();
        $this->moderate($s, $q2, 'screen')->assertOk();

        $this->assertFalse($q1->fresh()->on_screen);
        $this->assertTrue($q2->fresh()->on_screen);
        $this->assertSame(1, QaQuestion::where('on_screen', true)->count());

        $this->moderate($s, $q2, 'unscreen')->assertOk();
        $this->assertSame(0, QaQuestion::where('on_screen', true)->count());
    }

    public function test_masquer_retire_la_question_du_public_et_de_l_ecran(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $this->ask($s, $a)->assertOk();
        $q = QaQuestion::firstOrFail();
        $this->moderate($s, $q, 'screen')->assertOk();

        $this->moderate($s, $q, 'hide')->assertOk();

        $this->assertSame([], $this->publicQa($s, $a));
        $this->assertFalse($q->fresh()->on_screen);
        $this->actingAs($this->admin())->getJson("/admin/surveys/{$s->id}/live-data")->assertJsonPath('qa', [])->assertJsonPath('qa_hidden', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'qa_moderated']);
        $this->moderate($s, $q, 'publish')->assertOk();   // réversible
        $this->assertCount(1, $this->publicQa($s, $a));
    }

    public function test_la_moderation_est_reservee_au_formateur_et_limitee_a_son_sondage(): void
    {
        $s = $this->live();
        $other = $this->live();
        $this->ask($s, $this->joinAs($s))->assertOk();
        $q = QaQuestion::firstOrFail();

        $this->postJson("/admin/surveys/{$s->id}/qa/{$q->id}", ['action' => 'hide'])->assertUnauthorized();   // sans connexion
        $this->moderate($other, $q, 'hide')->assertNotFound();                                                  // mauvais sondage
        $this->moderate($s, $q, 'inconnue')->assertStatus(422);
        $this->assertSame('publiee', $q->fresh()->status);
    }

    public function test_le_formateur_peut_rouvrir_ou_fermer_les_questions(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $this->actingAs($this->admin());

        $this->postJson("/admin/surveys/{$s->id}/live", ['action' => 'qa_lock'])->assertOk()->assertJsonPath('survey.qa_locked', true);
        $this->ask($s, $a)->assertStatus(409);
        $this->postJson("/admin/surveys/{$s->id}/live", ['action' => 'qa_unlock'])->assertOk();
        $this->ask($s, $a)->assertOk();
    }

    public function test_supprimer_un_participant_ne_supprime_pas_ses_questions(): void
    {
        $s = $this->live();
        $a = $this->joinAs($s);
        $this->ask($s, $a)->assertOk();

        DB::table('survey_respondents')->delete();

        $this->assertSame(1, QaQuestion::count());
        $this->assertNull(QaQuestion::first()->respondent_id);
    }

    public function test_un_verrou_de_base_de_donnees_donne_un_503_a_reessayer_et_non_une_erreur_500(): void
    {
        $s = $this->live();
        $tok = $this->joinAs($s);
        $q = QaQuestion::create(['survey_id' => $s->id, 'text' => 'Une question publiée ?', 'status' => QaQuestion::PUBLISHED]);
        $this->mock(\App\Services\QaService::class)->shouldReceive('vote')->andThrow(new \Illuminate\Database\QueryException('sqlite', 'insert into qa_votes', [], new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked')));

        $r = $this->vote($s, $tok, $q->id);

        $r->assertStatus(503)->assertJsonPath('reason', 'occupe')->assertHeader('Retry-After', '2');
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_un_verrou_leve_directement_par_pdo_au_debut_de_la_transaction_donne_aussi_un_503(): void
    {
        $s = $this->live();
        $tok = $this->joinAs($s);
        $q = QaQuestion::create(['survey_id' => $s->id, 'text' => 'Une question publiée ?', 'status' => QaQuestion::PUBLISHED]);
        // c'est ce que PHP lève quand BEGIN IMMEDIATE n'obtient pas le verrou d'écriture dans le délai : une PDOException brute
        $this->mock(\App\Services\QaService::class)->shouldReceive('vote')->andThrow(new \PDOException('SQLSTATE[HY000]: General error: 5 database is locked'));

        $this->vote($s, $tok, $q->id)->assertStatus(503)->assertJsonPath('reason', 'occupe');
    }

    public function test_une_autre_erreur_de_base_de_donnees_n_est_pas_masquee(): void
    {
        $s = $this->live();
        $tok = $this->joinAs($s);
        $q = QaQuestion::create(['survey_id' => $s->id, 'text' => 'Une question publiée ?', 'status' => QaQuestion::PUBLISHED]);
        $this->mock(\App\Services\QaService::class)->shouldReceive('vote')->andThrow(new \Illuminate\Database\QueryException('sqlite', 'insert', [], new \PDOException('SQLSTATE[23000]: UNIQUE constraint failed')));

        $this->vote($s, $tok, $q->id)->assertStatus(500);
    }
}
