<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Tableau de bord « en direct » du formateur : état de chaque test en cours (progression, temps restant, connexion).
 *
 * « Dernière vue » d'un appareil = une entrée du cache fichier mise à jour à chaque envoi/battement de cœur : AUCUNE écriture
 * dans la base (le battement de cœur reste en lecture seule pour SQLite). Toutes les données du tableau sortent de requêtes
 * groupées (nombre de requêtes constant, quel que soit le nombre de participants).
 */
class LiveBoard
{
    public const ONLINE_SECONDS = 35;     // battement de cœur toutes les ~15 s : au-delà, l'appareil est « instable »
    public const STALE_SECONDS = 90;      // au-delà : « déconnecté »
    private const TTL = 180;

    public static function touch(int $attemptId): void
    {
        try {
            Cache::put('seen:'.$attemptId, now()->getTimestampMs(), self::TTL);
        } catch (\Throwable $e) {
            // le tableau de bord n'est jamais une raison de refuser une réponse
        }
    }

    /** online | stale | offline, d'après la dernière vue (ou, à défaut, le début du test). */
    public static function status(?int $seenMs, int $startedMs, int $nowMs): string
    {
        $age = ($nowMs - ($seenMs ?? $startedMs)) / 1000;

        return $age <= self::ONLINE_SECONDS ? 'online' : ($age <= self::STALE_SECONDS ? 'stale' : 'offline');
    }

    /** @return array<string, mixed> */
    public static function snapshot(): array
    {
        $nowMs = now()->getTimestampMs();
        $open = Attempt::with('participant')->where('status', Attempt::OPEN)->orderBy('id')->get();
        $ids = $open->pluck('id')->all();

        $progress = $ids ? DB::table('attempt_questions as aq')
            ->leftJoin('attempt_answers as aa', 'aa.attempt_question_id', '=', 'aq.id')
            ->whereIn('aq.attempt_id', $ids)->groupBy('aq.attempt_id')
            ->selectRaw('aq.attempt_id, count(distinct aq.id) as total, count(distinct case when aa.id is not null then aq.id end) as answered, count(distinct case when aq.flagged = 1 then aq.id end) as flagged')
            ->get()->keyBy('attempt_id') : collect();

        $seen = $ids ? Cache::many(array_map(fn ($id) => 'seen:'.$id, $ids)) : [];
        $leaves = $ids ? AttemptEventSummary::computeMany($open->mapWithKeys(fn ($a) => [$a->id => $a->started_at->getTimestampMs()])->all(), $nowMs) : [];

        $rows = [];
        $counts = ['online' => 0, 'stale' => 0, 'offline' => 0];
        $pctSum = 0;
        foreach ($open as $a) {
            $p = $progress->get($a->id);
            $total = (int) ($p->total ?? 0);
            $answered = (int) ($p->answered ?? 0);
            $st = self::status($seen['seen:'.$a->id] ?? null, $a->started_at->getTimestampMs(), $nowMs);
            $counts[$st]++;
            $pctSum += $total ? $answered / $total * 100 : 0;
            $l = $leaves[$a->id] ?? ['count' => 0, 'away' => 0, 'open' => false];
            $rows[] = [
                'id' => $a->id, 'name' => $a->holderName(), 'type' => $a->type->value, 'typeLabel' => $a->typeLabel(),
                'remaining' => (int) max(0, floor(($a->deadline_at->getTimestampMs() - $nowMs) / 1000)),
                'total' => $total, 'answered' => $answered, 'flagged' => (int) ($p->flagged ?? 0),
                'status' => $st, 'seenAgo' => isset($seen['seen:'.$a->id]) ? (int) round(($nowMs - $seen['seen:'.$a->id]) / 1000) : null,
                'leaves' => (int) $l['count'], 'away' => (int) $l['away'], 'awayNow' => (bool) ($l['open'] ?? false), 'extra' => (int) $a->extra_minutes,
                'url' => route('admin.results.show', $a),
            ];
        }

        $finished = Attempt::with('participant')->where('status', Attempt::DONE)->orderByDesc('ended_at')->limit(10)->get()->map(fn ($a) => [
            'id' => $a->id, 'name' => $a->holderName(), 'typeLabel' => $a->typeLabel(), 'score' => Scorer::format($a->score), 'total' => (int) $a->total,
            'pct' => (int) $a->pct, 'admis' => (bool) $a->admis, 'at' => $a->ended_at?->format('H:i'), 'leaves' => (int) $a->leave_count, 'url' => route('admin.results.show', $a),
        ])->all();

        return [
            'now' => $nowMs, 'locked' => Setting::startsLocked(), 'open' => $rows, 'finished' => $finished,
            'cards' => [
                'open' => count($rows), 'online' => $counts['online'], 'stale' => $counts['stale'], 'offline' => $counts['offline'],
                'doneToday' => Attempt::where('status', Attempt::DONE)->whereDate('ended_at', today())->count(),
                'avgProgress' => $rows ? (int) round($pctSum / count($rows)) : 0,
                'leaving' => count(array_filter($rows, fn ($r) => $r['awayNow'])),
            ],
        ];
    }
}
