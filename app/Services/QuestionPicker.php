<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class QuestionPicker
{
    public const CACHE_KEY = 'qcm.active-questions';

    /**
     * Tire jusqu'à $n questions actives en alternant les thèmes (rotation sur les thèmes mélangés),
     * puis mélange le résultat. Même algorithme que `pick()` de l'application d'origine.
     *
     * @return Collection<int, Question>
     */
    public function pick(int $n): Collection
    {
        // Liste des questions actives mise en cache 60 s (invalidée dès que la banque change : voir Question::booted()).
        $active = Cache::remember(self::CACHE_KEY, 60, fn () => Question::query()->where('is_active', true)->whereNull('archived_at')->get(['id', 'theme_id', 'type']));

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
