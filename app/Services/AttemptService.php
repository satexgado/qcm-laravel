<?php

namespace App\Services;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\AttemptQuestion;
use App\Models\Invitation;
use App\Models\Participant;
use App\Models\Question;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttemptService
{
    public function __construct(private QuestionPicker $picker)
    {
    }

    /**
     * Crée une tentative du type donné (tirage + ordre des options).
     * Entraînement : sans participant ni convocation. Évaluation : liée à sa convocation, qui ne peut donner lieu
     * qu'à une seule tentative (si elle existe déjà, elle est renvoyée : reprise).
     */
    public function start(?Participant $participant, TestType $type, ?Invitation $invitation = null): Attempt
    {
        // Tout ce qui est lecture (tirage, options, mélange) est fait AVANT la transaction : le verrou d'écriture SQLite
        // n'est tenu que pour 3 requêtes (verrou convocation, création, insertion groupée) — décisif lors d'un démarrage groupé.
        $picked = $this->picker->pick($type->questions())->pluck('id');
        $byId = Question::with('options:id,question_id')->whereIn('id', $picked)->get(['id', 'type'])->keyBy('id');
        $plan = [];
        foreach ($picked as $pos => $id) {
            $q = $byId[$id]; // conserve l'ordre du tirage
            $ids = $q->options->pluck('id')->all();
            if ($q->type !== 'v') { // Vrai/Faux garde l'ordre Vrai, Faux
                shuffle($ids);
            }
            $plan[] = ['question_id' => $q->id, 'position' => $pos, 'option_order' => json_encode($ids), 'flagged' => false];
        }
        $limit = $type->durationMin();

        return DB::transaction(function () use ($participant, $type, $invitation, $plan, $limit) {
            if ($invitation) {
                $existing = Invitation::query()->lockForUpdate()->findOrFail($invitation->id)->attempt;
                if ($existing) {
                    return $existing;
                }
            }

            $now = now();
            $attempt = Attempt::create([
                'token' => (string) Str::ulid(),
                'participant_id' => $participant?->id,
                'invitation_id' => $invitation?->id,
                'type' => $type->value,
                'number' => $participant ? $participant->attempts()->where('type', $type->value)->count() + 1 : 1,
                'started_at' => $now,
                'deadline_at' => $now->copy()->addMinutes($limit),
                'limit_min' => $limit,
                'status' => Attempt::OPEN,
            ]);

            AttemptQuestion::insert(array_map(fn ($r) => $r + ['attempt_id' => $attempt->id], $plan));

            return $attempt;
        });
    }

    /**
     * Point d'entrée UNIQUE de l'enregistrement des réponses (autosauvegarde, reprise après coupure, battement de cœur).
     *
     * Chaque opération est « l'état complet d'une question » horodaté par le client (heure corrigée sur celle du serveur) :
     *   ['q' => idQuestion, 'opts' => [idOption…], 'ts' => ms]   et/ou   ['q' => idQuestion, 'flag' => bool, 'ts' => ms]
     * Elle est IDEMPOTENTE (rejouer deux fois = même résultat) et indépendante de l'ordre d'arrivée : pour chaque question,
     * l'horodatage le plus récent l'emporte (« dernière écriture gagne »), même entre deux appareils.
     *
     * Délai de grâce : après l'échéance, seules les opérations horodatées AVANT l'échéance sont acceptées, pendant
     * `grace_seconds` ; elles sont comptées dans `late_sync_count`. Au-delà, la tentative est clôturée.
     *
     * @param  array<int, array{q:int, opts?:array<int,int>, flag?:bool, ts:int}>  $ops
     * @return array{closed:bool, applied:int, ignored:int, rejected:array<int,int>}
     */
    public function sync(Attempt $attempt, array $ops, ?int $pos = null, array $events = []): array
    {
        // Battement de cœur (aucune modification, position inchangée) : LECTURE SEULE, sans transaction ni verrou d'écriture.
        // C'est la requête la plus fréquente (toutes les ~15 s par participant) : elle ne doit jamais gêner les vraies écritures.
        if (! $ops && ! $events && ($pos === null || $pos === $attempt->current_index)) {
            $closed = ! $attempt->isOpen() || now()->getTimestampMs() >= $attempt->deadline_at->getTimestampMs() + Setting::graceSeconds() * 1000;

            return ['closed' => $closed, 'applied' => 0, 'ignored' => 0, 'rejected' => []];
        }

        return DB::transaction(fn () => $this->applyOps($attempt, $ops, $pos, $events));
    }

    /** @return array{closed:bool, applied:int, ignored:int, rejected:array<int,int>} */
    private function applyOps(Attempt $attempt, array $ops, ?int $pos, array $events = []): array
    {
        $result = ['closed' => false, 'applied' => 0, 'ignored' => 0, 'rejected' => []];

        $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id); // état frais
        $nowMs = now()->getTimestampMs();
        $deadlineMs = $attempt->deadline_at->getTimestampMs();
        $graceMs = Setting::graceSeconds() * 1000;
        if (! $attempt->isOpen() || $nowMs >= $deadlineMs + $graceMs) {
            $result['closed'] = true;

            return $result;
        }
        $afterDeadline = $nowMs > $deadlineMs;
        $startedMs = $attempt->started_at->getTimestampMs();

        $qids = array_values(array_unique(array_map(fn ($o) => (int) ($o['q'] ?? 0), $ops)));
        $items = $qids ? $attempt->items()->with(['question:id,type', 'answers'])->whereIn('question_id', $qids)->get()->keyBy('question_id') : collect();

        $late = 0;
        foreach ($ops as $op) {
            $q = (int) ($op['q'] ?? 0);
            $item = $items->get($q);
            if (! $item) {
                $result['rejected'][] = $q;

                continue;
            }
            // Horodatage borné : jamais avant le début, jamais dans le futur (sinon une horloge détraquée gagnerait toujours).
            $ts = max($startedMs, min((int) ($op['ts'] ?? $nowMs), $nowMs + 2000));
            if ($afterDeadline && $ts > $deadlineMs) {
                $result['ignored']++; // saisie faite après la fin du temps : refusée

                continue;
            }

            $touched = false;
            if (array_key_exists('opts', $op)) {
                $opts = array_values(array_unique(array_map('intval', (array) $op['opts'])));
                if (array_diff($opts, $item->option_order) || ($item->question->type !== 'm' && count($opts) > 1)) {
                    $result['rejected'][] = $q;
                } elseif ($ts >= $item->answer_ts) {
                    $current = $item->answers->pluck('question_option_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
                    $new = $opts;
                    sort($new);
                    if ($current !== $new) {
                        $item->answers()->delete();
                        foreach ($opts as $oid) {
                            AttemptAnswer::create(['attempt_question_id' => $item->id, 'question_option_id' => $oid]);
                        }
                        $item->setRelation('answers', $item->answers()->get());
                    }
                    $item->answer_ts = $ts;
                    $touched = true;
                } else {
                    $result['ignored']++; // une saisie plus récente existe déjà (autre appareil ou envoi dans le désordre)
                }
            }
            if (array_key_exists('flag', $op)) {
                if ($ts >= $item->flag_ts) {
                    $item->flagged = (bool) $op['flag'];
                    $item->flag_ts = $ts;
                    $touched = true;
                } else {
                    $result['ignored']++;
                }
            }
            if ($touched) {
                $item->save();
                $result['applied']++;
                $late += $afterDeadline ? 1 : 0;
            }
        }

        $this->storeEvents($attempt, $events, $startedMs, $deadlineMs, $nowMs);

        $dirty = [];
        if ($late) {
            $dirty['late_sync_count'] = $attempt->late_sync_count + $late;
        }
        if ($pos !== null && ! $afterDeadline) {
            $dirty['current_index'] = $pos;
        }
        if ($dirty) {
            $attempt->update($dirty);
        }

        return $result;
    }

    /**
     * Raccourci historique : enregistre la réponse à une question « maintenant ».
     * Retourne false si la tentative n'accepte plus de réponses ou si les options ne correspondent pas à la question.
     *
     * @param  array<int>  $optionIds
     */
    public function answer(Attempt $attempt, int $questionId, array $optionIds): bool
    {
        $r = $this->sync($attempt, [['q' => $questionId, 'opts' => $optionIds, 'ts' => now()->getTimestampMs()]]);

        return ! $r['closed'] && $r['applied'] > 0 && $r['rejected'] === [];
    }

    /**
     * État complet connu du serveur (réponses, drapeaux, position, horloge) : renvoyé à chaque synchronisation.
     * Ne contient JAMAIS les bonnes réponses, les explications ni les codes.
     *
     * @return array<string, mixed>
     */
    public function state(Attempt $attempt, bool $refresh = true): array
    {
        if ($refresh) {
            $attempt->refresh();
        }
        // Une seule requête (au lieu de 2) : réponses et drapeaux de la tentative.
        $rows = DB::table('attempt_questions as aq')
            ->leftJoin('attempt_answers as aa', 'aa.attempt_question_id', '=', 'aq.id')
            ->where('aq.attempt_id', $attempt->id)->orderBy('aa.id')
            ->get(['aq.question_id', 'aq.flagged', 'aa.question_option_id']);

        $answers = [];
        $flags = [];
        foreach ($rows as $r) {
            if ($r->question_option_id !== null) {
                $answers[$r->question_id][] = (int) $r->question_option_id;
            }
            if ($r->flagged) {
                $flags[$r->question_id] = true;
            }
        }

        return [
            'status' => $attempt->status,
            'server_now' => now()->getTimestampMs(),
            'deadline' => $attempt->deadline_at->getTimestampMs(),
            'answers' => (object) $answers,
            'flags' => (object) $flags,
            'pos' => $attempt->current_index,
        ];
    }

    /** Clôture automatiquement quand l'échéance ET le délai de grâce sont dépassés. */
    public function closeIfExpired(Attempt $attempt): Attempt
    {
        if ($attempt->isOpen() && $attempt->isPastGrace()) {
            return $this->submit($attempt, 'auto');
        }

        return $attempt;
    }

    /**
     * Valide la tentative. Les dernières modifications en attente côté appareil ($ops) sont appliquées d'abord, dans la
     * même transaction (aucune réponse perdue entre le dernier envoi et la validation).
     *
     * @param  array<int, array>  $ops
     */
    public function submit(Attempt $attempt, string $mode, array $ops = [], array $events = []): Attempt
    {
        return DB::transaction(function () use ($attempt, $mode, $ops, $events) {
            if ($ops || $events) {
                $this->applyOps($attempt, $ops, null, $events);
            }
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $attempt->isOpen()) {
                return $attempt; // déjà soumise (double clic, cron + requête…)
            }

            // Soumission auto ou tardive : l'heure de fin est plafonnée à l'échéance.
            $end = $mode === 'auto' ? $attempt->deadline_at->copy() : now();
            if ($end->greaterThan($attempt->deadline_at)) {
                $end = $attempt->deadline_at->copy();
                $mode = 'auto';
            }

            $items = $attempt->items()->with(['answers', 'question.options'])->get();
            ['score' => $score, 'byPoints' => $byPoints] = $this->scoreItems($items);
            // Quelques UPDATE au lieu d'un par question : le verrou d'écriture est tenu très peu de temps (validation groupée).
            foreach ($byPoints as $pts => $ids) {
                AttemptQuestion::whereIn('id', $ids)->update(['points' => (float) $pts, 'is_correct' => (float) $pts >= 0.999]);
            }

            $total = $items->count();
            $pct = $total ? (int) round($score / $total * 100) : 0;
            $threshold = $attempt->type->threshold();
            $leaves = AttemptEventSummary::compute($attempt->id, $attempt->started_at->getTimestampMs(), $end->getTimestampMs());

            $attempt->update([
                'status' => Attempt::DONE, 'submit_mode' => $mode, 'ended_at' => $end,
                'duration_sec' => max(0, (int) round($end->diffInSeconds($attempt->started_at, true))),
                'score' => $score, 'total' => $total, 'pct' => $pct, 'threshold' => $threshold, 'admis' => $pct >= $threshold,
                'leave_count' => $leaves['count'], 'away_seconds' => $leaves['away'],
            ]);

            return $attempt->refresh();
        });
    }

    /** Nombre maximal d'événements « sortie de la page » conservés par tentative (garde-fou contre un envoi massif). */
    public const MAX_EVENTS = 500;

    /**
     * Journal des sorties de la page : horodatage borné comme les réponses (jamais avant le début, jamais dans le futur, rien après
     * l'échéance), insertion idempotente (un événement rejoué est ignoré), plafond par tentative. Sans effet si le réglage est coupé.
     *
     * @param  array<int, array{k:string, ts:int, src?:?string}>  $events
     */
    private function storeEvents(Attempt $attempt, array $events, int $startedMs, int $deadlineMs, int $nowMs): void
    {
        if (! $events || ! Setting::trackLeaves()) {
            return;
        }
        $room = self::MAX_EVENTS - DB::table('attempt_events')->where('attempt_id', $attempt->id)->count();
        if ($room <= 0) {
            return;
        }
        $rows = [];
        foreach ($events as $e) {
            $kind = $e['k'] ?? null;
            if (! in_array($kind, ['leave', 'return'], true)) {
                continue;
            }
            $ts = max($startedMs, min((int) ($e['ts'] ?? $nowMs), $nowMs + 2000));
            if ($ts > $deadlineMs) {
                continue;
            }
            $rows[] = ['attempt_id' => $attempt->id, 'kind' => $kind, 'src' => isset($e['src']) ? mb_substr((string) $e['src'], 0, 12) : null, 'at_ms' => $ts];
        }
        if ($rows) {
            DB::table('attempt_events')->insertOrIgnore(array_slice($rows, 0, $room));
        }
    }

    /**
     * Notation d'une tentative : points par question (voir Scorer::points) et score total arrondi à 2 décimales.
     * Les lignes doivent être chargées avec `answers` et `question.options`.
     *
     * @param  \Illuminate\Support\Collection<int, AttemptQuestion>  $items
     * @return array{score: float, byPoints: array<string, array<int>>}  byPoints : points => ids des lignes
     */
    public function scoreItems($items): array
    {
        $score = 0.0;
        $byPoints = [];
        foreach ($items as $item) {
            $correct = $item->question->options->where('is_correct', true)->pluck('id')->all();
            $pts = Scorer::points($item->answers->pluck('question_option_id')->all(), $correct, $item->question->type);
            $byPoints[(string) $pts][] = $item->id;
            $score += $pts;
        }

        return ['score' => round($score, 2), 'byPoints' => $byPoints];
    }

    /**
     * Recalcule une tentative TERMINÉE avec la règle actuelle (points partiels) à partir des réponses enregistrées.
     * Utilise le seuil figé de la tentative. Retourne l'avant/après ; n'écrit que si $apply.
     *
     * @return array{before: array<string, mixed>, after: array<string, mixed>, changed: bool}
     */
    public function rescore(Attempt $attempt, bool $apply): array
    {
        $items = $attempt->items()->with(['answers', 'question.options'])->get();
        ['score' => $score, 'byPoints' => $byPoints] = $this->scoreItems($items);
        $total = $items->count();
        $pct = $total ? (int) round($score / $total * 100) : 0;
        $admis = $pct >= (int) $attempt->threshold;

        $before = ['score' => (float) $attempt->score, 'pct' => (int) $attempt->pct, 'admis' => (bool) $attempt->admis];
        $after = ['score' => $score, 'pct' => $pct, 'admis' => $admis];
        $changed = $before !== $after || $items->contains(fn ($i) => $i->points === null);

        if ($apply && $changed) {
            DB::transaction(function () use ($attempt, $byPoints, $score, $pct, $admis) {
                foreach ($byPoints as $pts => $ids) {
                    AttemptQuestion::whereIn('id', $ids)->update(['points' => (float) $pts, 'is_correct' => (float) $pts >= 0.999]);
                }
                $attempt->update(['score' => $score, 'pct' => $pct, 'admis' => $admis]);
            });
        }

        return compact('before', 'after', 'changed');
    }
}
