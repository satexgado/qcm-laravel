<?php

namespace App\Services;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\AttemptQuestion;
use App\Models\Participant;
use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttemptService
{
    public function __construct(private QuestionPicker $picker)
    {
    }

    /** Crée une nouvelle tentative du type donné (tirage + ordre des options) et consomme l'autorisation de retentative de ce type. */
    public function start(Participant $participant, TestType $type): Attempt
    {
        return DB::transaction(function () use ($participant, $type) {
            $picked = $this->picker->pick($type->questions())->pluck('id');
            $byId = Question::with('options')->whereIn('id', $picked)->get()->keyBy('id');
            $questions = $picked->map(fn ($id) => $byId[$id]); // conserve l'ordre du tirage
            $limit = $type->durationMin();
            $now = now();

            $attempt = Attempt::create([
                'token' => (string) Str::ulid(),
                'participant_id' => $participant->id,
                'type' => $type->value,
                'number' => $participant->attempts()->where('type', $type->value)->count() + 1,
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

            $participant->retryAuthorizations()->where('type', $type->value)->delete();

            return $attempt;
        });
    }

    /**
     * Enregistre la réponse à une question. Retourne false si la tentative n'accepte plus de réponses
     * (terminée ou temps écoulé) ou si les options ne correspondent pas à la question.
     *
     * @param  array<int>  $optionIds
     */
    public function answer(Attempt $attempt, int $questionId, array $optionIds): bool
    {
        if (! $attempt->isOpen() || $attempt->isExpired()) {
            return false;
        }

        $item = $attempt->items()->with('question')->where('question_id', $questionId)->first();
        if (! $item) {
            return false;
        }

        $optionIds = array_values(array_unique(array_map('intval', $optionIds)));
        if (array_diff($optionIds, $item->option_order)) {
            return false;
        }
        if ($item->question->type !== 'm' && count($optionIds) > 1) {
            return false;
        }

        DB::transaction(function () use ($item, $optionIds) {
            $item->answers()->delete();
            foreach ($optionIds as $oid) {
                AttemptAnswer::create(['attempt_question_id' => $item->id, 'question_option_id' => $oid]);
            }
        });

        return true;
    }

    /** Clôture automatiquement si l'échéance est dépassée. */
    public function closeIfExpired(Attempt $attempt): Attempt
    {
        if ($attempt->isOpen() && $attempt->isExpired()) {
            return $this->submit($attempt, 'auto');
        }

        return $attempt;
    }

    public function submit(Attempt $attempt, string $mode): Attempt
    {
        return DB::transaction(function () use ($attempt, $mode) {
            $attempt = Attempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if (! $attempt->isOpen()) {
                return $attempt; // déjà soumise (double clic, cron + requête…)
            }

            // Soumission auto : l'heure de fin est plafonnée à l'échéance.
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
