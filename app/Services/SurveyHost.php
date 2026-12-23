<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyItem;
use Illuminate\Support\Facades\DB;

/**
 * Actions de l'animateur sur une session en direct. Chacune fait avancer la version de l'état (LiveChannel::hostChanged) : c'est ce qui
 * déclenche la mise à jour des téléphones et de la projection. Jamais appelé par un participant.
 */
class SurveyHost
{
    public function __construct(private LiveChannel $live)
    {
    }

    private function direct(Survey $s): void
    {
        if (! $s->isDirect()) {
            throw new SurveyException('mode', 409, "Cette action n'existe que pour une session en direct.");
        }
    }

    private function running(Survey $s): void
    {
        $this->direct($s);
        if ($s->status !== Survey::OPEN) {
            throw new SurveyException('non_demarree', 409, "La session n'est pas démarrée.");
        }
    }

    public function start(Survey $s): void
    {
        $this->direct($s);
        if (! SurveyEditor::canOpen($s)) {
            throw new SurveyException('vide', 422, 'Ajoutez au moins une question avant de démarrer.');
        }
        DB::transaction(function () use ($s) {
            $s->update(['status' => Survey::OPEN, 'opened_at' => $s->opened_at ?? now(), 'closed_at' => null]);
            $this->live->hostChanged($s);
        });
    }

    public function openItem(Survey $s, SurveyItem $item): void
    {
        $this->running($s);
        if ($item->survey_id !== $s->id) {
            throw new SurveyException('question', 404, 'Question inconnue.');
        }
        DB::transaction(function () use ($s, $item) {
            SurveyItem::where('survey_id', $s->id)->where('status', SurveyItem::OPEN)->where('id', '!=', $item->id)->update(['status' => SurveyItem::CLOSED, 'closed_at' => now()]);
            $item->update(['status' => SurveyItem::OPEN, 'opened_at' => now(), 'closed_at' => null, 'results_shown' => false]);
            $s->update(['current_item_id' => $item->id]);
            $this->live->hostChanged($s);
        });
    }

    public function closeItem(Survey $s): void
    {
        $this->running($s);
        $item = $s->currentItem;
        if (! $item || $item->status !== SurveyItem::OPEN) {
            throw new SurveyException('rien_d_ouvert', 409, "Aucune question n'est ouverte.");
        }
        DB::transaction(function () use ($s, $item) {
            $item->update(['status' => SurveyItem::CLOSED, 'closed_at' => now()]);
            $this->live->hostChanged($s);
        });
    }

    public function showResults(Survey $s, bool $show): void
    {
        $this->running($s);
        $item = $s->currentItem;
        if (! $item) {
            throw new SurveyException('rien_d_ouvert', 409, "Aucune question n'est en cours.");
        }
        DB::transaction(function () use ($s, $item, $show) {
            $item->update(['results_shown' => $show]);
            $this->live->hostChanged($s);
        });
    }

    /** Ouvre la question suivante (la première si aucune n'est en cours) ; ferme la précédente. */
    public function next(Survey $s): void
    {
        $this->running($s);
        $pos = $s->currentItem?->position ?? -1;
        $next = $s->items()->where('position', '>', $pos)->orderBy('position')->first();
        if (! $next) {
            throw new SurveyException('fin', 409, "C'est la dernière question.");
        }
        $this->openItem($s, $next);
    }

    public function end(Survey $s): void
    {
        $this->direct($s);
        DB::transaction(function () use ($s) {
            SurveyItem::where('survey_id', $s->id)->where('status', SurveyItem::OPEN)->update(['status' => SurveyItem::CLOSED, 'closed_at' => now()]);
            $s->update(['status' => Survey::CLOSED, 'closed_at' => now(), 'qa_locked' => true]);
            $this->live->hostChanged($s);
        });
    }

    public function setQaLocked(Survey $s, bool $locked): void
    {
        $this->direct($s);
        DB::transaction(function () use ($s, $locked) {
            $s->update(['qa_locked' => $locked]);
            $this->live->hostChanged($s);
        });
    }
}
