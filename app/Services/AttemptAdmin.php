<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

/**
 * Actions du formateur sur les tentatives : temps supplémentaire, réouverture d'un test validé, fin de tous les tests en cours.
 * Chaque action est bornée (durées, fenêtre de réouverture) et notée dans le journal d'audit par l'appelant.
 */
class AttemptAdmin
{
    public const MAX_EXTRA_MINUTES = 120;
    public const MAX_REOPEN_MINUTES = 60;

    public function __construct(private AttemptService $attempts)
    {
    }

    /** Peut-on encore ajouter du temps ? Seulement un test ouvert dont l'échéance + délai de grâce ne sont pas écoulés. */
    public function canAddTime(Attempt $a): bool
    {
        return $a->isOpen() && ! $a->isPastGrace();
    }

    /** @throws \DomainException  raison lisible par le formateur */
    public function addTime(Attempt $a, int $minutes): Attempt
    {
        if ($minutes < 1 || $minutes > self::MAX_EXTRA_MINUTES) {
            throw new \DomainException('Le temps ajouté doit être compris entre 1 et '.self::MAX_EXTRA_MINUTES.' minutes.');
        }

        return DB::transaction(function () use ($a, $minutes) {
            $a = Attempt::query()->lockForUpdate()->findOrFail($a->id);
            if (! $this->canAddTime($a)) {
                throw new \DomainException($a->isOpen() ? 'Le temps de ce test est déjà écoulé : il va être terminé automatiquement.' : "Ce test est déjà terminé (utilisez « Rouvrir le test »).");
            }
            $a->update(['deadline_at' => $a->deadline_at->copy()->addMinutes($minutes), 'extra_minutes' => (int) $a->extra_minutes + $minutes]);

            return $a;
        });
    }

    /** Ajoute du temps à TOUS les tests en cours dont le temps n'est pas écoulé. @return int nombre de tests concernés */
    public function addTimeToAll(int $minutes): int
    {
        if ($minutes < 1 || $minutes > self::MAX_EXTRA_MINUTES) {
            throw new \DomainException('Le temps ajouté doit être compris entre 1 et '.self::MAX_EXTRA_MINUTES.' minutes.');
        }
        $n = 0;
        foreach (Attempt::where('status', Attempt::OPEN)->pluck('id') as $id) {
            try {
                $this->addTime(Attempt::findOrFail($id), $minutes);
                $n++;
            } catch (\DomainException $e) {
                // test terminé entre-temps ou temps écoulé : ignoré
            }
        }

        return $n;
    }

    /** Fenêtre de réouverture (minutes après la validation) ; 0 = fonction désactivée. */
    public function reopenWindow(): int
    {
        return Setting::reopenWindowMinutes();
    }

    public function canReopen(Attempt $a): bool
    {
        $w = $this->reopenWindow();

        return $w > 0 && $a->isDone() && $a->ended_at !== null && $a->ended_at->copy()->addMinutes($w)->isFuture();
    }

    /**
     * Rouvre un test validé : il redevient « en cours » avec $remainingMinutes minutes devant lui. Les réponses et le journal des sorties
     * sont conservés ; la note est effacée (elle sera recalculée à la prochaine validation).
     *
     * @throws \DomainException
     */
    public function reopen(Attempt $a, int $remainingMinutes): Attempt
    {
        if ($remainingMinutes < 1 || $remainingMinutes > self::MAX_REOPEN_MINUTES) {
            throw new \DomainException('Le temps restant doit être compris entre 1 et '.self::MAX_REOPEN_MINUTES.' minutes.');
        }

        return DB::transaction(function () use ($a, $remainingMinutes) {
            $a = Attempt::query()->lockForUpdate()->findOrFail($a->id);
            if (! $this->canReopen($a)) {
                throw new \DomainException($this->reopenWindow() > 0
                    ? 'Ce test ne peut plus être rouvert (il n\'est pas validé, ou plus de '.$this->reopenWindow().' minutes se sont écoulées depuis sa validation).'
                    : 'La réouverture de tests est désactivée dans les réglages.');
            }
            DB::table('attempt_questions')->where('attempt_id', $a->id)->update(['points' => null, 'is_correct' => null]);
            $a->update([
                'status' => Attempt::OPEN, 'submit_mode' => null, 'ended_at' => null, 'duration_sec' => null,
                'score' => null, 'total' => null, 'pct' => null, 'threshold' => null, 'admis' => null,
                'leave_count' => 0, 'away_seconds' => 0, 'deadline_at' => now()->addMinutes($remainingMinutes),
            ]);

            return $a;
        });
    }

    /** Termine (valide) tous les tests en cours, avec les réponses déjà données. @return int nombre de tests terminés */
    public function closeAll(): int
    {
        $n = 0;
        foreach (Attempt::where('status', Attempt::OPEN)->get() as $a) {
            $r = $this->attempts->submit($a, 'admin');
            if ($r->isDone()) {
                $n++;
            }
        }

        return $n;
    }
}
