<?php

namespace App\Services;

use App\Models\QaQuestion;
use App\Models\QaVote;
use App\Models\Survey;
use App\Models\SurveyRespondent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Questions & réponses du public : poser, voter (un vote par appareil), modérer. Le compteur de votes est tenu dans la même transaction que le vote. */
class QaService
{
    public const ASK_PER_MINUTE = 5;
    public const TEXT_MIN = 3;

    public function __construct(private LiveChannel $live)
    {
    }

    private function open(Survey $s): void
    {
        if (! $s->isOpen()) {
            throw new SurveyException('ferme', 409, "La session n'est pas ouverte.");
        }
        if (! $s->isDirect() || ! $s->qa_enabled) {   // jamais en questionnaire, même si le réglage est resté coché
            throw new SurveyException('qa_absente', 409, "Les questions du public ne sont pas activées.");
        }
        if ($s->qa_locked) {
            throw new SurveyException('qa_verrouillee', 409, "L'animateur a fermé les questions.");
        }
    }

    public function ask(Survey $s, SurveyRespondent $r, string $text): QaQuestion
    {
        $this->open($s);
        $text = SurveyText::clean($text, QaQuestion::TEXT_MAX);
        if (mb_strlen($text) < self::TEXT_MIN) {
            throw new SurveyException('trop_court', 422, 'Votre question est trop courte.');
        }
        $key = 'qa-ask:'.$r->id;
        if (RateLimiter::tooManyAttempts($key, self::ASK_PER_MINUTE)) {
            throw new SurveyException('trop_vite', 429, 'Trop de questions à la suite : patientez un instant.', ['retry' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 60);

        $held = $s->qa_moderation === Survey::QA_PRE || SurveyText::containsBanned($text);
        $q = QaQuestion::create([
            'survey_id' => $s->id, 'respondent_id' => $r->id, 'text' => $text,
            'author_name' => $s->anonymity === Survey::ANON ? null : $r->displayName(),
            'status' => $held ? QaQuestion::PENDING : QaQuestion::PUBLISHED,
        ]);
        if (! $held) {
            $this->live->hostChanged($s);   // visible tout de suite : la version de l'état avance
        }

        return $q;
    }

    /** Pose ou retire le vote d'un appareil (idempotent : renvoyer le même état ne change rien). @return int nombre de votes */
    public function vote(Survey $s, SurveyRespondent $r, QaQuestion $q, bool $on): int
    {
        $this->open($s);
        if ($q->survey_id !== $s->id || $q->status !== QaQuestion::PUBLISHED) {
            throw new SurveyException('question', 404, 'Question inconnue.');
        }

        return DB::transaction(function () use ($q, $r, $on) {
            $has = QaVote::where('qa_question_id', $q->id)->where('respondent_id', $r->id)->exists();
            if ($on && ! $has) {
                try {
                    QaVote::create(['qa_question_id' => $q->id, 'respondent_id' => $r->id]);
                    QaQuestion::whereKey($q->id)->increment('votes_count');
                } catch (QueryException) {
                    // vote déjà posé par un envoi simultané : rien à faire
                }
            } elseif (! $on && $has) {
                QaVote::where('qa_question_id', $q->id)->where('respondent_id', $r->id)->delete();
                QaQuestion::whereKey($q->id)->where('votes_count', '>', 0)->decrement('votes_count');
            }

            return (int) QaQuestion::whereKey($q->id)->value('votes_count');
        });
    }

    /** Modération par l'animateur : publish | hide | answer | unanswer | screen | unscreen. */
    public function moderate(Survey $s, QaQuestion $q, string $action): void
    {
        if ($q->survey_id !== $s->id) {
            throw new SurveyException('question', 404, 'Question inconnue.');
        }
        DB::transaction(function () use ($s, $q, $action) {
            switch ($action) {
                case 'publish':
                    $q->update(['status' => QaQuestion::PUBLISHED]);
                    break;
                case 'hide':
                    $q->update(['status' => QaQuestion::HIDDEN, 'on_screen' => false]);
                    break;
                case 'answer':
                    $q->update(['status' => QaQuestion::ANSWERED, 'answered_at' => now(), 'on_screen' => false]);
                    break;
                case 'unanswer':
                    $q->update(['status' => QaQuestion::PUBLISHED, 'answered_at' => null]);
                    break;
                case 'screen':
                    QaQuestion::where('survey_id', $s->id)->where('on_screen', true)->update(['on_screen' => false]);   // une seule à la fois (index unique partiel)
                    $q->update(['on_screen' => true, 'status' => $q->status === QaQuestion::ANSWERED ? QaQuestion::ANSWERED : QaQuestion::PUBLISHED]);
                    break;
                case 'unscreen':
                    $q->update(['on_screen' => false]);
                    break;
                default:
                    throw new SurveyException('action', 422, 'Action inconnue.');
            }
            $this->live->hostChanged($s);
        });
    }
}
