<?php

namespace App\Exports;

use App\Models\Attempt;
use App\Models\Question;
use App\Services\Scorer;
use App\Services\TypeFilter;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;

class ResultsExport implements Export, WithMultipleSheets
{
    /** @param string $filter clé de App\Services\TypeFilter (par défaut : évaluations seulement) */
    public function __construct(private string $filter = TypeFilter::EVALUATIONS)
    {
    }

    public function sheets(): array
    {
        $query = Attempt::with(['participant', 'items.question.theme', 'items.question.options', 'items.answers'])
            ->where('status', Attempt::DONE)->orderBy('started_at');
        TypeFilter::apply($query, $this->filter, 'type');
        $done = $query->get();

        $r1 = [['Nom', 'Prénom', 'Type de test', 'Date', 'Heure', 'Tentative', 'Score', 'Total', 'Pourcentage (%)', 'Statut', 'Durée (min)', 'Mode de soumission']];
        $r2 = [['Nom', 'Prénom', 'Type de test', 'Tentative', 'Date', 'N°', 'ID question', 'Thème', 'Type de question', 'Énoncé', 'Réponse donnée', 'Bonne réponse', 'Résultat', 'Points']];

        // Nom/prénom sont saisis par les candidats : neutralise l'injection de formules Excel (= + - @).
        $safe = fn (string $s) => preg_match('/^[=+\-@\t\r]/', $s) ? "'".$s : $s;

        foreach ($done as $a) {
            // Entraînement anonyme : pas de participant.
            $nom = $a->participant ? $safe($a->participant->nom) : 'Anonyme';
            $prenom = $a->participant ? $safe($a->participant->prenom) : '';
            $r1[] = [$nom, $prenom, $a->type->label(), $a->started_at->format('d/m/Y'), $a->started_at->format('H:i'), $a->number, $a->score, $a->total, $a->pct,
                $a->admis ? 'Admis' : 'Non admis', round($a->duration_sec / 60, 1), $a->modeLabel()];

            foreach ($a->items as $it) {
                $opts = $it->question->options;
                $given = $it->answers->pluck('question_option_id')->all();
                $r2[] = [$nom, $prenom, $a->type->label(), $a->number, $a->started_at->format('d/m/Y'), $it->position + 1, $it->question->code,
                    $it->question->theme->name, Question::TYPE_LABELS[$it->question->type] ?? '', $it->question->text,
                    $opts->whereIn('id', $given)->pluck('label')->implode(' ; ') ?: 'Sans réponse',
                    $opts->where('is_correct', true)->pluck('label')->implode(' ; '),
                    match (Scorer::state($it->points ?? ($it->is_correct ? 1.0 : 0.0))) { 'full' => 'Correct', 'partial' => 'Partiel', default => 'Incorrect' },
                    $it->points ?? ($it->is_correct ? 1.0 : 0.0)];
            }
        }

        $stats = DB::table('attempt_questions as aq')->join('attempts as a', 'a.id', '=', 'aq.attempt_id')->where('a.status', Attempt::DONE)->tap(fn ($q) => TypeFilter::apply($q, $this->filter, 'a.type'))
            ->groupBy('aq.question_id')->selectRaw('aq.question_id, count(*) as n, sum(coalesce(aq.points, case when aq.is_correct = 1 then 1.0 else 0.0 end)) as ok')
            ->get()->keyBy('question_id');

        $r3 = [['ID', 'Thème', 'Type de question', 'Énoncé', 'Active', 'Présentations', 'Points obtenus', 'Points perdus', 'Taux de réussite (%)', "Taux d'échec (%)"]];
        foreach (Question::with('theme')->orderBy('code')->get() as $q) {
            $s = $stats->get($q->id);
            $n = $s->n ?? 0; $ok = round((float) ($s->ok ?? 0), 2);   // points obtenus (les choix multiples comptent pour une fraction)
            $r3[] = [$q->code, $q->theme->name, Question::TYPE_LABELS[$q->type], $q->text, $q->is_active ? 'Oui' : 'Non', $n, $ok, $n - $ok,
                $n ? round($ok / $n * 100) : '', $n ? round(($n - $ok) / $n * 100) : ''];
        }

        return [new ArraySheet('Résultats', $r1), new ArraySheet('Détail', $r2), new ArraySheet('Statistiques par question', $r3)];
    }
}

class ArraySheet implements FromArray, ShouldAutoSize, WithTitle
{
    public function __construct(private string $title, private array $rows)
    {
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function title(): string
    {
        return $this->title;
    }
}

