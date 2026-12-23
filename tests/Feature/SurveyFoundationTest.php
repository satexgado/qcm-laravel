<?php

namespace Tests\Feature;

use App\Models\QaQuestion;
use App\Models\QaVote;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;
use App\Models\SurveyResponseValue;
use App\Services\InvitationService;
use App\Services\SurveyCode;
use Database\Seeders\SurveyDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Bloc 1 du module Sondages : tables, unicités garanties par la base, cascades, codes et jeton d'appareil. */
class SurveyFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['surveys', 'survey_items', 'survey_item_options', 'survey_respondents', 'survey_responses', 'survey_response_values', 'qa_questions', 'qa_votes'];

    private function survey(array $over = []): Survey
    {
        return Survey::create($over + ['title' => 'Test']);
    }

    private function item(Survey $s, string $type = SurveyItem::SINGLE, int $pos = 1): SurveyItem
    {
        $i = SurveyItem::create(['survey_id' => $s->id, 'position' => $pos, 'type' => $type, 'text' => 'Question ?']);
        $i->options()->create(['position' => 0, 'label' => 'A']);
        $i->options()->create(['position' => 1, 'label' => 'B']);

        return $i;
    }

    private function person(Survey $s, string $seed = 'a'): SurveyRespondent
    {
        return SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => hash('sha256', $seed)]);
    }

    public function test_les_huit_tables_existent_et_aucune_table_du_qcm_n_a_change(): void
    {
        foreach (self::TABLES as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        // Le QCM n'a reçu aucune colonne du module.
        foreach (['attempts', 'questions', 'participants', 'invitations'] as $t) {
            $this->assertEmpty(array_filter(Schema::getColumnListing($t), fn ($c) => str_contains($c, 'survey')), $t);
        }
    }

    public function test_valeurs_par_defaut_d_un_sondage(): void
    {
        $s = $this->survey()->fresh();

        $this->assertSame(Survey::MODE_QUESTIONNAIRE, $s->mode);
        $this->assertSame(Survey::DRAFT, $s->status);
        $this->assertSame(Survey::ANON, $s->anonymity);
        $this->assertSame(Survey::RESULTS_HOST, $s->results_policy);
        $this->assertFalse($s->qa_enabled);
        $this->assertSame(0, $s->state_rev);
        $this->assertFalse($s->isOpen());
    }

    public function test_code_de_sondage_6_caracteres_sans_ambiguite_et_unique(): void
    {
        $codes = [];
        foreach (range(1, 40) as $_) {
            $codes[] = $this->survey()->join_code;
        }

        $this->assertCount(40, array_unique($codes));
        foreach ($codes as $c) {
            $this->assertMatchesRegularExpression('/^['.InvitationService::ALPHABET.']{6}$/', $c);
        }
        $this->expectException(QueryException::class);
        $this->survey(['join_code' => $codes[0]]);
    }

    public function test_saisie_du_code_tolerante(): void
    {
        $this->assertSame('ABC234', SurveyCode::normalize(' abc-234 '));
        $this->assertNull(SurveyCode::normalize('ABC23'));
        $this->assertNull(SurveyCode::normalize('ABCDE-FGHJK'));   // un code de convocation n'est pas un code de sondage
        $this->assertNull(SurveyCode::normalize(null));
    }

    public function test_jeton_d_appareil_seule_l_empreinte_est_stockee(): void
    {
        $s = $this->survey();
        $token = bin2hex(random_bytes(16));
        $r = SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => SurveyRespondent::hashToken($token)]);

        $this->assertSame(64, strlen($r->device_hash));
        $this->assertNotSame($token, $r->device_hash);
        $this->assertSame(0, DB::table('survey_respondents')->where('device_hash', $token)->count());
        $this->assertSame($r->id, SurveyRespondent::findByToken($s->id, $token)?->id);
        $this->assertNull(SurveyRespondent::findByToken($s->id, bin2hex(random_bytes(16))));
        $this->assertArrayNotHasKey('device_hash', $r->toArray());   // jamais exposé dans une réponse JSON
    }

    public function test_jeton_mal_forme_refuse_avant_toute_requete(): void
    {
        foreach ([null, '', 'court', str_repeat('a', 65), "abc'; DROP TABLE surveys;--aaaaaaaaaaaa", str_repeat('é', 30)] as $bad) {
            $this->assertFalse(SurveyRespondent::isValidToken($bad));
        }
        $this->assertTrue(SurveyRespondent::isValidToken(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=')));
        $this->assertNull(SurveyRespondent::findByToken($this->survey()->id, 'court'));
    }

    public function test_un_appareil_ne_compte_qu_une_fois_par_sondage_mais_peut_rejoindre_deux_sondages(): void
    {
        $a = $this->survey();
        $b = $this->survey();
        $this->person($a, 'x');
        $this->person($b, 'x');   // même appareil, autre sondage : autorisé

        $this->expectException(QueryException::class);
        $this->person($a, 'x');
    }

    public function test_une_seule_reponse_par_question_et_par_appareil(): void
    {
        $s = $this->survey();
        $i = $this->item($s);
        $p = $this->person($s);
        SurveyResponse::create(['item_id' => $i->id, 'respondent_id' => $p->id]);

        $this->expectException(QueryException::class);
        SurveyResponse::create(['item_id' => $i->id, 'respondent_id' => $p->id]);
    }

    public function test_une_option_ne_peut_etre_cochee_qu_une_fois_dans_une_reponse(): void
    {
        $s = $this->survey();
        $i = $this->item($s, SurveyItem::MULTIPLE);
        $r = SurveyResponse::create(['item_id' => $i->id, 'respondent_id' => $this->person($s)->id]);
        SurveyResponseValue::create(['response_id' => $r->id, 'option_id' => $i->options[0]->id]);
        SurveyResponseValue::create(['response_id' => $r->id, 'option_id' => $i->options[1]->id]);   // autre option : ok

        $this->expectException(QueryException::class);
        SurveyResponseValue::create(['response_id' => $r->id, 'option_id' => $i->options[0]->id]);
    }

    public function test_un_vote_par_appareil_et_par_question_de_la_qr(): void
    {
        $s = $this->survey(['mode' => Survey::MODE_DIRECT, 'qa_enabled' => true]);
        $q = QaQuestion::create(['survey_id' => $s->id, 'text' => 'Et les supports ?']);
        $p = $this->person($s);
        QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $p->id]);

        $this->assertSame(0, $q->fresh()->votes_count);   // le compteur est tenu par le code du vote (bloc 6), pas par un déclencheur caché
        $this->expectException(QueryException::class);
        QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $p->id]);
    }

    public function test_une_seule_question_a_l_ecran_par_sondage(): void
    {
        $s = $this->survey(['mode' => Survey::MODE_DIRECT, 'qa_enabled' => true]);
        $other = $this->survey(['mode' => Survey::MODE_DIRECT, 'qa_enabled' => true]);
        QaQuestion::create(['survey_id' => $s->id, 'text' => 'Q1', 'on_screen' => true]);
        QaQuestion::create(['survey_id' => $s->id, 'text' => 'Q2', 'on_screen' => false]);
        QaQuestion::create(['survey_id' => $s->id, 'text' => 'Q3', 'on_screen' => false]);
        QaQuestion::create(['survey_id' => $other->id, 'text' => 'Autre sondage', 'on_screen' => true]);   // autre sondage : ok

        $this->expectException(QueryException::class);
        QaQuestion::create(['survey_id' => $s->id, 'text' => 'Q4', 'on_screen' => true]);
    }

    public function test_supprimer_un_sondage_supprime_tout_son_contenu_et_rien_d_autre(): void
    {
        $keep = $this->survey(['title' => 'À garder']);
        $keepItem = $this->item($keep);
        $keepPerson = $this->person($keep, 'keep');
        SurveyResponse::create(['item_id' => $keepItem->id, 'respondent_id' => $keepPerson->id]);

        $s = $this->survey(['mode' => Survey::MODE_DIRECT, 'qa_enabled' => true]);
        $i = $this->item($s);
        $p = $this->person($s, 'doomed');
        $r = SurveyResponse::create(['item_id' => $i->id, 'respondent_id' => $p->id]);
        SurveyResponseValue::create(['response_id' => $r->id, 'option_id' => $i->options[0]->id]);
        $q = QaQuestion::create(['survey_id' => $s->id, 'respondent_id' => $p->id, 'text' => 'Q ?']);
        QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $p->id]);

        $s->delete();

        foreach (['survey_items', 'survey_item_options', 'survey_respondents', 'survey_responses', 'survey_response_values', 'qa_questions', 'qa_votes'] as $t) {
            $expected = ['survey_items' => 1, 'survey_item_options' => 2, 'survey_respondents' => 1, 'survey_responses' => 1][$t] ?? 0;
            $this->assertSame($expected, DB::table($t)->count(), $t);
        }
        $this->assertSame(1, Survey::count());
    }

    public function test_la_question_d_un_participant_supprime_reste_en_anonyme(): void
    {
        $s = $this->survey(['mode' => Survey::MODE_DIRECT, 'qa_enabled' => true]);
        $p = $this->person($s);
        $q = QaQuestion::create(['survey_id' => $s->id, 'respondent_id' => $p->id, 'text' => 'Q ?']);

        $p->delete();

        $this->assertNull($q->fresh()->respondent_id);
        $this->assertNotNull($q->fresh());
    }

    public function test_cle_de_regroupement_du_nuage_de_mots(): void
    {
        $this->assertSame('ecole', SurveyResponseValue::textKey('  École '));
        $this->assertSame('tres bien', SurveyResponseValue::textKey("Très   BIEN"));
        $this->assertSame(SurveyResponseValue::textKey('Énergie'), SurveyResponseValue::textKey('energie'));
    }

    public function test_config_de_question_et_nombre_de_choix(): void
    {
        $s = $this->survey();
        $multi = SurveyItem::create(['survey_id' => $s->id, 'position' => 1, 'type' => SurveyItem::MULTIPLE, 'text' => 'Q', 'config' => ['max_choices' => 2]]);
        $single = SurveyItem::create(['survey_id' => $s->id, 'position' => 2, 'type' => SurveyItem::SINGLE, 'text' => 'Q']);
        $free = SurveyItem::create(['survey_id' => $s->id, 'position' => 3, 'type' => SurveyItem::MULTIPLE, 'text' => 'Q']);

        $this->assertSame(2, $multi->fresh()->maxChoices());
        $this->assertSame(1, $single->maxChoices());
        $this->assertNull($free->maxChoices());
        $this->assertTrue($multi->hasChoices());
    }

    public function test_l_etat_de_l_animateur_n_est_pas_modifiable_en_masse(): void
    {
        $s = $this->survey();
        $s->update(['state_rev' => 99]);   // doit être ignoré : seule une action de l'animateur le fait avancer

        $this->assertSame(0, $s->fresh()->state_rev);
    }

    public function test_le_jeu_de_demonstration_se_charge_et_reste_coherent(): void
    {
        $this->seed(SurveyDemoSeeder::class);

        $this->assertSame(2, Survey::count());
        $this->assertSame(1, QaQuestion::count());
        $this->assertSame(QaQuestion::first()->votes_count, QaVote::count());
        $this->assertSame(6, SurveyResponse::count());
    }

    public function test_la_migration_se_defait_et_se_refait_proprement(): void
    {
        $migration = require database_path('migrations/2026_12_15_000000_create_survey_tables.php');

        $migration->down();
        foreach (self::TABLES as $t) {
            $this->assertFalse(Schema::hasTable($t), $t);
        }
        $migration->up();
        foreach (self::TABLES as $t) {
            $this->assertTrue(Schema::hasTable($t), $t);
        }
        // L'index unique partiel est recréé avec les tables.
        $this->assertSame(1, DB::selectOne("SELECT count(*) AS n FROM sqlite_master WHERE name = 'qa_questions_one_on_screen'")->n);
    }
}
