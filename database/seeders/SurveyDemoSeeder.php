<?php

namespace Database\Seeders;

use App\Models\QaQuestion;
use App\Models\QaVote;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;
use App\Models\SurveyResponseValue;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Jeu de démonstration du module Sondages (à lancer à la main : `php artisan db:seed --class=SurveyDemoSeeder`).
 * Volontairement absent de DatabaseSeeder : il ne doit jamais s'ajouter à une vraie base.
 */
class SurveyDemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->questionnaire();
        $this->direct();
    }

    private function questionnaire(): Survey
    {
        $s = Survey::create(['title' => 'Avis sur la formation (démo)', 'mode' => Survey::MODE_QUESTIONNAIRE, 'status' => Survey::OPEN]);
        $this->item($s, 1, SurveyItem::SINGLE, 'Comment avez-vous trouvé le rythme ?', ['Trop lent', 'Adapté', 'Trop rapide']);
        $this->item($s, 2, SurveyItem::MULTIPLE, 'Quels sujets vous ont servi ?', ['Sécurité', 'Réseau', 'Bases de données', 'Développement'], ['max_choices' => 2]);
        $this->item($s, 3, SurveyItem::SCALE, 'Votre satisfaction globale', [], ['low_label' => 'Faible', 'high_label' => 'Excellente']);
        $this->item($s, 4, SurveyItem::TEXT, 'Un commentaire ?');

        return $s;
    }

    private function direct(): Survey
    {
        $s = Survey::create(['title' => 'Session en direct (démo)', 'mode' => Survey::MODE_DIRECT, 'status' => Survey::OPEN, 'qa_enabled' => true]);
        $one = $this->item($s, 1, SurveyItem::SINGLE, 'Quel outil utilisez-vous le plus ?', ['Excel', 'Word', 'Un navigateur']);
        $this->item($s, 2, SurveyItem::WORDS, 'Un mot pour décrire cette journée', [], ['max_words' => 3]);

        $people = [];
        foreach (range(1, 6) as $i) {
            $people[] = SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => hash('sha256', 'demo-'.$i)]);
        }
        foreach ($people as $i => $p) {
            $r = SurveyResponse::create(['item_id' => $one->id, 'respondent_id' => $p->id]);
            SurveyResponseValue::create(['response_id' => $r->id, 'option_id' => $one->options[$i % 3]->id]);
        }
        $q = QaQuestion::create(['survey_id' => $s->id, 'respondent_id' => $people[0]->id, 'text' => 'Les supports seront-ils envoyés ?']);
        foreach (array_slice($people, 1, 3) as $p) {
            QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $p->id]);
        }
        $q->update(['votes_count' => 3]);

        return $s;
    }

    private function item(Survey $s, int $pos, string $type, string $text, array $options = [], array $config = []): SurveyItem
    {
        $item = SurveyItem::create(['survey_id' => $s->id, 'position' => $pos, 'type' => $type, 'text' => $text, 'config' => $config ?: null]);
        foreach (array_values($options) as $i => $label) {
            $item->options()->create(['position' => $i, 'label' => Str::limit($label, 200, '')]);
        }

        return $item->load('options');
    }
}
