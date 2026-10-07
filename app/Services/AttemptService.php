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
        return DB::transaction(function () use ($participant, $type, $invitation) {
            if ($invitation) {
                $existing = Invitation::query()->lockForUpdate()->findOrFail($invitation->id)->attempt;
                if ($existing) {
                    return $existing;
                }
            }

            $picked = $this->picker->pick($type->questions())->pluck('id');
            $byId = Question::with('options')->whereIn('id', $picked)->get()->keyBy('id');
            $questions = $picked->map(fn ($id) => $byId[$id]); // conserve l'ordre du tirage
            $limit = $type->durationMin();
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

            foreach ($questions as $pos => $q) {
                $ids = $q->options->pluck('id')->all();
                if ($q->type !== 'v') { // Vrai/Faux garde l'ordre Vrai, Faux
                    shuffle($ids);
                }
                AttemptQuestion::create(['attempt_id' => $attempt->id, 'question_id' => $q->id, 'position' => $pos, 'option_order' => $ids]);
            }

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
    public function sync(Attempt $attempt, array $ops, ?int $pos = null): array
    {
        return DB::transaction(fn () => $this->applyOps($attempt, $ops, $pos));
    }

    /** @return array{closed:bool, applied:int, ignored:int, rejected:array<int,int>} */
    private function applyOps(Attempt $attempt, array $ops, ?int $pos): array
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
        $items = $qids ? $attempt->items()->with(['question', 'answers'])->whereIn('question_id', $qids)->get()->keyBy('question_id') : collect();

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
    public function state(Attempt $attempt): array
    {
        $attempt->refresh();
        $items = $attempt->items()->with('answers')->get();

        return [
            'status' => $attempt->status,
            'server_now' => now()->getTimestampMs(),
            'deadline' => $attempt->deadline_at->getTimestampMs(),
            'answers' => (object) $items->filter(fn ($i) => $i->answers->isNotEmpty())
                ->mapWithKeys(fn ($i) => [$i->question_id => $i->answers->pluck('question_option_id')->map(fn ($v) => (int) $v)->values()->all()])->all(),
            'flags' => (object) $items->filter->flagged->mapWithKeys(fn ($i) => [$i->question_id => true])->all(),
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
    public function submit(Attempt $attempt, string $mode, array $ops = []): Attempt
    {
        return DB::transaction(function () use ($attempt, $mode, $ops) {
            if ($ops) {
                $this->applyOps($attempt, $ops, null);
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
            $score = 0;
            foreach ($items as $item) {
                $correct = $item->question->options->where('is_correct', true)->pluck('id')->all();
                $ok = Scorer::isCorrect($item->answers->pluck('question_option_id')->all(), $correct);
                $item->update(['is_correct' => $ok]);
                $score += $ok ? 1 : 0;
            }

            $total = $items->count();
            $pct = $total ? (int) round($score / $total * 100) : 0;
            $threshold = $attempt->type->threshold();

            $attempt->update([
                'status' => Attempt::DONE, 'submit_mode' => $mode, 'ended_at' => $end,
                'duration_sec' => max(0, (int) round($end->diffInSeconds($attempt->started_at, true))),
                'score' => $score, 'total' => $total, 'pct' => $pct, 'threshold' => $threshold, 'admis' => $pct >= $threshold,
            ]);

            return $attempt->refresh();
        });
    }
}
