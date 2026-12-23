<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Str;

/** Nettoyage du texte saisi par le public et filtre de mots masqués (réglage « survey_banned_words », un mot par ligne ou séparés par des virgules). */
class SurveyText
{
    /** Retire les caractères de contrôle, réduit les espaces, coupe à $max caractères. */
    public static function clean(?string $text, int $max): string
    {
        $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', (string) $text) ?? '';
        $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');

        return mb_substr($t, 0, $max);
    }

    /** @return list<string> mots masqués, normalisés (minuscules, sans accents) */
    public static function bannedWords(): array
    {
        $raw = (string) Setting::get('survey_banned_words', '');

        return array_values(array_unique(array_filter(array_map(
            fn ($w) => Str::lower(Str::ascii(trim($w))),
            preg_split('/[\r\n,;]+/', $raw) ?: []
        ), fn ($w) => $w !== '')));
    }

    /** Vrai si le texte contient un mot masqué (mot entier, casse et accents ignorés). */
    public static function containsBanned(string $text): bool
    {
        $words = self::bannedWords();
        if ($words === []) {
            return false;
        }
        $hay = ' '.preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))).' ';
        foreach ($words as $w) {
            if (str_contains($hay, ' '.preg_replace('/[^a-z0-9]+/', ' ', $w).' ')) {
                return true;
            }
        }

        return false;
    }
}
