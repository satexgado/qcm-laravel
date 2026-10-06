<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Support\Collection;

class QuestionPicker
{
    /**
     * Tire jusqu'à $n questions actives en alternant les thèmes (rotation sur les thèmes mélangés),
     * puis mélange le résultat. Même algorithme que `pick()` de l'application d'origine.
     *
     * @return Collection<int, Question>
     */
    public function pick(?int $n = null): Collection
    {
        $n ??= (int) config('qcm.questions_per_attempt');
        $active = Question::query()->where('is_active', true)->get(['id', 'theme_id', 'type']);

        $groups = $active->shuffle()->groupBy('theme_id')->map(fn ($g) => $g->values()->all())->all();
        $themeIds = collect(array_keys($groups))->shuffle()->values()->all();

        $n = min($n, $active->count());
        $out = [];
        $k = 0;
        while (count($out) < $n && $themeIds) {
            $tid = $themeIds[$k % count($themeIds)];
            if ($groups[$tid]) {
                $out[] = array_pop($groups[$tid]);
            }
            $k++;
        }

        return collect($out)->shuffle()->values();
    }
}
