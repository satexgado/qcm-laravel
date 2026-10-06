<?php

namespace App\Services;

class Scorer
{
    /**
     * Une question est juste si l'ensemble des options données est exactement l'ensemble des bonnes options.
     * Aucune réponse = faux.
     *
     * @param  array<int>  $given
     * @param  array<int>  $correct
     */
    public static function isCorrect(array $given, array $correct): bool
    {
        if (count($given) === 0) {
            return false;
        }
        $g = array_values(array_unique(array_map('intval', $given)));
        $c = array_values(array_unique(array_map('intval', $correct)));
        sort($g);
        sort($c);

        return $g === $c;
    }
}
