<?php

namespace App\Services;

use App\Models\Attempt;
use App\Models\Survey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Effacement des anciennes données personnelles, à la demande du formateur uniquement (jamais automatique).
 * Une sauvegarde « avant-purge » est faite d'abord : si elle échoue, rien n'est effacé.
 * La banque de questions, les comptes formateurs, les réglages et les sondages eux-mêmes ne sont jamais touchés.
 */
class DataPurge
{
    public const PERIODS = [6, 12, 24, 36];

    public function __construct(private BackupService $backups)
    {
    }

    /** @return array{anonymous: int, participants: int, attempts: int, invitations: int, respondents: int} */
    public function counts(int $months): array
    {
        $cutoff = $this->cutoff($months);
        $people = $this->participants($cutoff)->pluck('id');

        return [
            'anonymous' => $this->anonymous($cutoff)->count(),
            'participants' => $people->count(),
            'attempts' => DB::table('attempts')->whereIn('participant_id', $people)->count(),
            'invitations' => DB::table('invitations')->whereIn('participant_id', $people)->count(),
            'respondents' => $this->respondents($cutoff)->count(),
        ];
    }

    /** @return array{anonymous: int, participants: int, attempts: int, invitations: int, respondents: int, backup: string} */
    public function run(int $months): array
    {
        $safety = $this->backups->create('avant-purge');   // lève BackupException : on s'arrête avant d'effacer quoi que ce soit
        $cutoff = $this->cutoff($months);

        $done = DB::transaction(function () use ($months, $cutoff) {
            $counts = $this->counts($months);
            $this->anonymous($cutoff)->delete();
            // Tentatives, convocations et réponses partent en cascade.
            DB::table('participants')->whereIn('id', $this->participants($cutoff)->pluck('id'))->delete();
            // Une question du public peut survivre à son auteur : son nom est retiré.
            DB::table('qa_questions')->whereIn('survey_id', $this->oldSurveys($cutoff))->update(['author_name' => null]);
            $this->respondents($cutoff)->delete();

            return $counts;
        });

        return $done + ['backup' => $safety['name']];
    }

    private function cutoff(int $months): Carbon
    {
        return now()->subMonthsNoOverflow(max(1, $months));
    }

    /** Entraînements anonymes terminés avant la limite. */
    private function anonymous(Carbon $cutoff): Builder
    {
        return DB::table('attempts')->whereNull('participant_id')->where('status', Attempt::DONE)->where('started_at', '<', $cutoff);
    }

    /** Candidats sans aucune activité depuis la limite (ni test, ni convocation) et sans test en cours. */
    private function participants(Carbon $cutoff): Builder
    {
        return DB::table('participants as p')->where('p.created_at', '<', $cutoff)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('attempts')->whereColumn('attempts.participant_id', 'p.id')
                ->where(fn ($w) => $w->where('started_at', '>=', $cutoff)->orWhere('status', Attempt::OPEN)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invitations')->whereColumn('invitations.participant_id', 'p.id')->where('created_at', '>=', $cutoff));
    }

    private function oldSurveys(Carbon $cutoff): Builder
    {
        return DB::table('surveys')->select('id')->where('status', Survey::CLOSED)->where('closed_at', '<', $cutoff);
    }

    /** Participants (et donc réponses) des sondages fermés avant la limite. */
    private function respondents(Carbon $cutoff): Builder
    {
        return DB::table('survey_respondents')->whereIn('survey_id', $this->oldSurveys($cutoff));
    }
}
