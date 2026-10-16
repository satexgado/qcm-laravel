<?php

namespace App\Services;

use App\Models\Attempt;
use Illuminate\Support\Collection;

class AttemptReport
{
    /** Détail question par question d'une tentative (réponse donnée / bonne réponse / explication). */
    public static function items(Attempt $attempt): Collection
    {
        $items = $attempt->items()->with(['question.theme', 'question.options', 'answers'])->get();

        return $items->map(function ($it) {
            $opts = $it->question->options;
            $given = $it->answers->pluck('question_option_id')->all();

            return [
                'num' => $it->position + 1,
                'code' => $it->question->code,
                'theme' => $it->question->theme->name,
                'theme_pos' => (int) $it->question->theme->position,
                'type' => $it->question->type,
                'text' => $it->question->text,
                'explanation' => $it->question->explanation,
                'given' => $opts->whereIn('id', $given)->pluck('label')->implode(' ; ') ?: 'Sans réponse',
                'correct' => $opts->where('is_correct', true)->pluck('label')->implode(' ; '),
                'ok' => $it->is_correct, // null tant que la tentative est en cours
                'points' => $it->points,
                'state' => Scorer::state($it->points ?? ($it->is_correct === null ? null : ($it->is_correct ? 1.0 : 0.0))), // full | partial | none
            ];
        });
    }

    /**
     * Résultats par thème : points obtenus / nombre de questions, dans l'ordre des thèmes de la banque.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @return array<int, array{name: string, points: float, total: int, pct: int}>
     */
    public static function themes(Collection $items): array
    {
        return $items->groupBy('theme')->map(function ($g, $name) {
            $points = round((float) $g->sum(fn ($i) => $i['points'] ?? ($i['ok'] ? 1 : 0)), 2);
            $total = $g->count();

            return ['name' => $name, 'points' => $points, 'total' => $total, 'pct' => $total ? (int) round($points / $total * 100) : 0, 'pos' => $g->min('theme_pos')];
        })->sortBy('pos')->values()->all();
    }
}
