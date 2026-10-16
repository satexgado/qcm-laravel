<?php

namespace App\Services;

/**
 * Paquets mDNS (DNS multicast, RFC 6762) minimaux : lire les questions d'une requête, construire la réponse « A » pour un nom
 * `.local`. Aucune entrée n'est jamais trusted : tout paquet mal formé est ignoré sans exception (le répondeur tourne en arrière-plan).
 */
class Mdns
{
    public const TYPE_A = 1;
    public const TYPE_ANY = 255;
    public const CLASS_IN = 1;

    /**
     * Questions d'une REQUÊTE (QR = 0). Retourne [] pour une réponse, un paquet tronqué ou invalide.
     *
     * @return array<int, array{name: string, type: int, class: int, unicast: bool, raw: string}>
     */
    public static function questions(string $packet): array
    {
        $len = strlen($packet);
        if ($len < 12) {
            return [];
        }
        $h = unpack('nid/nflags/nqd/nan/nns/nar', $packet);
        if (($h['flags'] & 0x8000) !== 0 || $h['qd'] < 1 || $h['qd'] > 10) {   // réponse, ou nombre de questions invraisemblable
            return [];
        }

        $out = [];
        $pos = 12;
        for ($i = 0; $i < $h['qd']; $i++) {
            $start = $pos;
            $name = self::readName($packet, $pos);
            if ($name === null || $pos + 4 > $len) {
                return $out;
            }
            $t = unpack('ntype/nclass', substr($packet, $pos, 4));
            $pos += 4;
            $out[] = [
                'name' => $name, 'type' => $t['type'], 'class' => $t['class'] & 0x7FFF, 'unicast' => ($t['class'] & 0x8000) !== 0,
                'raw' => substr($packet, $start, $pos - $start),
            ];
        }

        return $out;
    }

    /** Une des questions demande-t-elle l'adresse IPv4 de ce nom ? (insensible à la casse) */
    public static function wants(array $questions, string $name): bool
    {
        foreach ($questions as $q) {
            if (strcasecmp($q['name'], $name) === 0 && $q['class'] === self::CLASS_IN && in_array($q['type'], [self::TYPE_A, self::TYPE_ANY], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Réponse « A » pour $name. Multicast : identifiant 0, sans question. Réponse unicast à un résolveur ancien : on reprend
     * l'identifiant et la question de la requête ($echo).
     *
     * @param  array{id: int, raw: string}|null  $echo
     */
    public static function answer(string $name, string $ipv4, int $ttl = 120, ?array $echo = null): string
    {
        $ip = @inet_pton($ipv4);
        if ($ip === false || strlen($ip) !== 4) {
            throw new \InvalidArgumentException('Adresse IPv4 invalide.');
        }
        $header = pack('nnnnnn', $echo['id'] ?? 0, 0x8400, $echo ? 1 : 0, 1, 0, 0);   // QR=1, AA=1
        $record = self::encodeName($name).pack('nnNn', self::TYPE_A, 0x8000 | self::CLASS_IN, $ttl, 4).$ip;   // bit 15 = « cache-flush »

        return $header.($echo['raw'] ?? '').$record;
    }

    public static function encodeName(string $name): string
    {
        $out = '';
        foreach (explode('.', trim($name, '.')) as $label) {
            $out .= chr(strlen($label)).$label;
        }

        return $out."\0";
    }

    /** Lit un nom DNS (avec pointeurs de compression) ; null si invalide. $pos est avancé après le nom de la question. */
    private static function readName(string $p, int &$pos): ?string
    {
        $labels = [];
        $cur = $pos;
        $jumped = false;
        $hops = 0;
        $len = strlen($p);
        while (true) {
            if ($cur >= $len || $hops++ > 20) {
                return null;
            }
            $n = ord($p[$cur]);
            if ($n === 0) {
                $cur++;
                break;
            }
            if (($n & 0xC0) === 0xC0) {                 // pointeur de compression
                if ($cur + 1 >= $len) {
                    return null;
                }
                $ptr = (($n & 0x3F) << 8) | ord($p[$cur + 1]);
                if (! $jumped) {
                    $pos = $cur + 2;
                    $jumped = true;
                }
                $cur = $ptr;

                continue;
            }
            if ($n > 63 || $cur + 1 + $n > $len) {
                return null;
            }
            $labels[] = substr($p, $cur + 1, $n);
            $cur += 1 + $n;
            if (count($labels) > 15) {
                return null;
            }
        }
        if (! $jumped) {
            $pos = $cur;
        }

        return implode('.', $labels);
    }
}
