<?php

namespace App\Services;

use Illuminate\Support\Str;

class NameNormalizer
{
    /** NOM normalisé : sans accents, espaces compactés, majuscules (équivalent de `norm` de l'app d'origine). */
    public static function norm(?string $s): string
    {
        $s = Str::ascii(preg_replace('/\s+/u', ' ', trim((string) $s)));

        return mb_strtoupper(trim($s));
    }

    /** Prénom : « jean-pierre d'arc » → « Jean-Pierre D'Arc ». */
    public static function titleCase(?string $s): string
    {
        $s = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $s)));

        return preg_replace_callback('/(^|[\s\-\'’])(\S)/u', fn ($m) => $m[1].mb_strtoupper($m[2]), $s);
    }

    public static function key(string $nom, string $prenom): string
    {
        return self::norm($nom).'|'.self::norm($prenom);
    }
}
