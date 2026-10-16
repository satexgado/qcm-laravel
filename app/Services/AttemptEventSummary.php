<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Résumé des sorties de la page d'une tentative : relie chaque « leave » au « return » suivant.
 * Une sortie encore ouverte à la fin du test est refermée à la fin du test. Les absences plus courtes que le seuil
 * (réglage) sont listées mais ne comptent pas dans le total (un écran qui se verrouille ne doit pas accuser le candidat).
 */
class AttemptEventSummary
{
    /**
     * @param  int  $endMs  fin du test (ms) : sert à refermer une sortie restée ouverte
     * @return array{count: int, away: int, items: array<int, array{at: int, dur: int, src: ?string, significant: bool}>}
     *         at = secondes depuis le début du test ; dur = durée de l'absence (s) ; count/away = sorties significatives seulement
     */
    public static function compute(int $attemptId, int $startedMs, int $endMs, ?int $minSeconds = null): array
    {
        $min = $minSeconds ?? Setting::leaveMinSeconds();
        $rows = DB::table('attempt_events')->where('attempt_id', $attemptId)->orderBy('at_ms')->orderBy('id')->get(['kind', 'src', 'at_ms']);

        $items = [];
        $open = null;
        foreach ($rows as $r) {
            if ($r->kind === 'leave' && $open === null) {
                $open = $r;
            } elseif ($r->kind === 'return' && $open !== null) {
                $items[] = self::item($open, $r->at_ms, $startedMs, $min);
                $open = null;
            }
        }
        if ($open !== null) {
            $items[] = self::item($open, max($endMs, $open->at_ms), $startedMs, $min);
        }

        $significant = array_filter($items, fn ($i) => $i['significant']);

        return ['count' => count($significant), 'away' => (int) array_sum(array_column($significant, 'dur')), 'items' => $items];
    }

    private static function item(object $leave, int $endMs, int $startedMs, int $min): array
    {
        $dur = (int) max(0, round(($endMs - $leave->at_ms) / 1000));

        return ['at' => (int) max(0, round(($leave->at_ms - $startedMs) / 1000)), 'dur' => $dur, 'src' => $leave->src, 'significant' => $dur >= $min];
    }
}
