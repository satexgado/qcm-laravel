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

    /**
     * Points d'une question (0 à 1).
     *  - Choix unique et vrai/faux : 1 si la réponse est exacte, 0 sinon.
     *  - Choix multiples avec N bonnes réponses : (bonnes cochées − mauvaises cochées) / N, jamais en dessous de 0.
     *    Cocher tout ne rapporte donc rien ; ne rien cocher = 0.
     *
     * @param  array<int>  $given
     * @param  array<int>  $correct
     */
    public static function points(array $given, array $correct, string $type): float
    {
        $g = array_values(array_unique(array_map('intval', $given)));
        $c = array_values(array_unique(array_map('intval', $correct)));
        if (! $g || ! $c) {
            return 0.0;
        }
        if ($type !== 'm') {
            return self::isCorrect($g, $c) ? 1.0 : 0.0;
        }

        $good = count(array_intersect($g, $c));
        $bad = count(array_diff($g, $c));

        return round(max(0, ($good - $bad) / count($c)), 3);
    }

    /** Score affiché à la française, sans zéros inutiles : 27,5 · 14 · 0. */
    public static function format(float|int|string|null $v): string
    {
        $s = rtrim(rtrim(number_format((float) $v, 2, ',', ''), '0'), ',');

        return $s === '' ? '0' : $s;
    }

    /** « Correct » / « Partiel » / « Incorrect » (null tant que la question n'est pas notée). */
    public static function state(?float $points): ?string
    {
        if ($points === null) {
            return null;
        }

        return $points >= 0.999 ? 'full' : ($points > 0 ? 'partial' : 'none');
    }
}
