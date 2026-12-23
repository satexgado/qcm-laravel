<?php

namespace App\Services;

use App\Models\Survey;
use Illuminate\Support\Facades\Cache;

/** Adresse que les téléphones doivent ouvrir pour rejoindre un sondage (celle du PC sur le réseau, pas « localhost » vu depuis l'admin). */
class SurveyUrl
{
    public static function base(): ?string
    {
        $address = app(NetworkInfo::class)->selected()['address'] ?? null;

        return $address ? NetworkInfo::url($address, (int) (request()->getPort() ?: 80)) : null;
    }

    /** Lien direct (le QR l'encode). Null si aucune adresse réseau n'est détectée. */
    public static function join(Survey $s): ?string
    {
        $base = self::base();

        return $base ? $base.'/s/'.$s->join_code : null;
    }

    public static function qr(?string $url): ?string
    {
        return $url ? Cache::remember('qr:'.md5($url), 3600, fn () => NetworkInfo::qrSvg($url)) : null;
    }
}
