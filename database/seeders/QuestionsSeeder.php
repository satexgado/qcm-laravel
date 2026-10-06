<?php

namespace Database\Seeders;

use App\Models\Question;
use App\Models\Theme;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class QuestionsSeeder extends Seeder
{
    /** Importe la banque (idempotent : clé = code Qxxx ; l'état actif/inactif n'est pas écrasé). */
    public function run(): void
    {
        $data = json_decode(file_get_contents(__DIR__.'/data/questions.json'), true, 512, JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            $themes = [];
            foreach ($data['themes'] as $i => $name) {
                $themes[$name] = Theme::updateOrCreate(['name' => $name], ['position' => $i])->id;
            }

            foreach ($data['questions'] as $row) {
                $q = Question::updateOrCreate(['code' => $row['code']], [
                    'theme_id' => $themes[$row['theme']],
                    'type' => $row['type'],
                    'text' => $row['text'],
                    'explanation' => $row['explanation'],
                    'source' => $row['source'],
                ]);

                // Mise à jour en place (par position) : ne jamais supprimer d'options, sinon les réponses
                // déjà données par les candidats disparaîtraient par cascade.
                foreach ($row['options'] as $pos => $opt) {
                    $q->options()->updateOrCreate(['position' => $pos], ['label' => $opt['label'], 'is_correct' => $opt['correct']]);
                }
                $q->options()->where('position', '>=', count($row['options']))->delete();
            }
        });
    }
}
