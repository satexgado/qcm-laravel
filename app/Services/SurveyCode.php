<?php

namespace App\Services;

use App\Models\Survey;

/** Code court d'un sondage (6 caractères, à taper ou à scanner). Même alphabet sans ambiguïté que les convocations, mais saisie séparée (/s). */
class SurveyCode
{
    public const LENGTH = 6;

    public static function generate(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= InvitationService::ALPHABET[random_int(0, strlen(InvitationService::ALPHABET) - 1)];
            }
        } while (Survey::where('join_code', $code)->exists());

        return $code;
    }

    /** Saisie tolérante (casse, espaces, tiret) → forme canonique, ou null si le format est impossible. */
    public static function normalize(?string $input): ?string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $input));

        return strlen($c) === self::LENGTH ? $c : null;
    }
}
