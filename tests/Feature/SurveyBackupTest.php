<?php

namespace Tests\Feature;

use App\Models\QaQuestion;
use App\Models\QaVote;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;
use App\Models\SurveyResponseValue;
use App\Services\BackupService;
use Illuminate\Support\Facades\DB;

/** Les tables du module Sondages suivent les sauvegardes et la restauration, comme le reste de la base. */
class SurveyBackupTest extends FileDbTestCase
{
    private function populate(): array
    {
        $s = Survey::create(['title' => 'Sauvegardé', 'mode' => 'direct', 'status' => 'ouvert', 'opened_at' => now(), 'qa_enabled' => true]);
        $item = SurveyItem::create(['survey_id' => $s->id, 'position' => 0, 'type' => 'choix_unique', 'text' => 'Q ?']);
        $o = $item->options()->create(['position' => 0, 'label' => 'Oui']);
        $r = SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => hash('sha256', 'abc')]);
        $resp = SurveyResponse::create(['item_id' => $item->id, 'respondent_id' => $r->id]);
        SurveyResponseValue::create(['response_id' => $resp->id, 'option_id' => $o->id]);
        $q = QaQuestion::create(['survey_id' => $s->id, 'respondent_id' => $r->id, 'text' => 'Et les supports ?', 'votes_count' => 1, 'on_screen' => true]);
        QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $r->id]);

        return [$s, $q];
    }

    private function counts(): array
    {
        $out = [];
        foreach (['surveys', 'survey_items', 'survey_item_options', 'survey_respondents', 'survey_responses', 'survey_response_values', 'qa_questions', 'qa_votes'] as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    public function test_une_sauvegarde_contient_les_sondages_et_la_restauration_les_redonne_a_l_identique(): void
    {
        $svc = new BackupService;
        [$s, $q] = $this->populate();
        $before = $this->counts();
        $this->assertSame(array_fill_keys(array_keys($before), 1), $before);

        $name = $svc->create('manuelle')['name'];
        $svc->verify($svc->path($name));   // l'archive est valide, base incluse

        // Dégâts : le sondage est supprimé (cascade), un autre est créé
        $s->delete();
        Survey::create(['title' => 'Créé après la sauvegarde']);
        $this->assertSame(0, DB::table('qa_votes')->count());

        $svc->restore($name);

        $this->assertSame($before, $this->counts());
        $this->assertSame('Sauvegardé', Survey::firstOrFail()->title);
        $this->assertTrue(QaQuestion::firstOrFail()->on_screen);
        $this->assertSame(1, QaQuestion::firstOrFail()->votes_count);
        // l'index unique partiel « une seule question à l'écran » survit à la restauration
        $this->assertSame(1, DB::selectOne("select count(*) n from sqlite_master where name = 'qa_questions_one_on_screen'")->n);
        $this->expectException(\Illuminate\Database\QueryException::class);
        QaQuestion::create(['survey_id' => Survey::firstOrFail()->id, 'text' => 'Deuxième à l\'écran', 'on_screen' => true]);
    }

    public function test_apres_restauration_les_nouveaux_identifiants_restent_coherents(): void
    {
        $svc = new BackupService;
        [$s] = $this->populate();
        $name = $svc->create('manuelle')['name'];
        Survey::create(['title' => 'Autre']);

        $svc->restore($name);

        $new = Survey::create(['title' => 'Après restauration']);
        $this->assertGreaterThan($s->id, $new->id);
        $this->assertMatchesRegularExpression('/^[A-Z2-9]{6}$/', $new->join_code);
    }
}
