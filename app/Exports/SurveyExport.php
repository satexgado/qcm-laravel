<?php

namespace App\Exports;

use App\Models\QaQuestion;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Services\SurveyResults;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Export Excel d'un sondage : Synthèse (une ligne par question), Détail (une ligne par choix / mot / note), Réponses (une ligne par
 * participant, numérotés ; le nom n'y figure que si le sondage n'est pas anonyme) et Q&R.
 * Tout texte saisi par le public est neutralisé contre l'injection de formules (= + - @).
 */
class SurveyExport implements Export, WithMultipleSheets
{
    public function __construct(private Survey $survey)
    {
    }

    private static function safe(mixed $v): mixed
    {
        return is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;
    }

    public function sheets(): array
    {
        $s = $this->survey;
        $named = $s->anonymity !== Survey::ANON;
        $data = SurveyResults::forSurvey($s);

        $summary = [['N°', 'Question', 'Type', 'Réponses', 'Résultat']];
        $detail = [['N°', 'Question', 'Élément', 'Nombre', 'Pourcentage (%)']];
        foreach ($data['items'] as $i => $row) {
            /** @var SurveyItem $item */
            $item = $row['item'];
            $r = $row['result'];
            $n = $i + 1;
            $text = self::safe($item->text);
            $label = match ($item->type) {
                SurveyItem::SINGLE => 'Choix unique', SurveyItem::MULTIPLE => 'Choix multiple', SurveyItem::SCALE => 'Échelle 1 à 5', SurveyItem::TEXT => 'Réponse libre', default => 'Nuage de mots',
            };
            $result = '';
            if (isset($r['options'])) {
                foreach ($r['options'] as $o) {
                    $detail[] = [$n, $text, self::safe($o['label']), $o['count'], $o['pct']];
                }
                $top = collect($r['options'])->sortByDesc('count')->first();
                $result = $r['n'] && $top ? self::safe($top['label']).' ('.$top['pct'].' %)' : '';
            } elseif (isset($r['dist'])) {
                foreach ($r['dist'] as $k => $c) {
                    $detail[] = [$n, $text, 'Note '.($k + 1), $c, $r['n'] ? round($c / $r['n'] * 100) : 0];
                }
                $result = $r['avg'] !== null ? 'Moyenne '.str_replace('.', ',', (string) $r['avg']) : '';
            } elseif (isset($r['words'])) {
                foreach ($r['words'] as $w) {
                    $detail[] = [$n, $text, self::safe($w['word']), $w['count'], ''];
                }
                $result = count($r['words']).' mot(s) distinct(s)';
            } elseif (isset($r['texts'])) {
                foreach ($r['texts'] as $t) {
                    if (! $t['hidden']) {
                        $detail[] = [$n, $text, self::safe($t['text']), '', ''];
                    }
                }
                $result = count(array_filter($r['texts'], fn ($t) => ! $t['hidden'])).' réponse(s)';
            }
            $summary[] = [$n, $text, $label, $r['n'], $result];
        }

        $sheets = [new ArraySheet('Synthèse', $summary), new ArraySheet('Détail', $detail), new ArraySheet('Réponses', $this->perRespondent($named))];
        if ($s->qa_enabled) {
            $qa = [['Question du public', 'Votes', 'Statut', 'Auteur']];
            foreach ($s->qaQuestions()->where('status', '!=', QaQuestion::HIDDEN)->orderByDesc('votes_count')->orderBy('id')->get() as $q) {
                $qa[] = [self::safe($q->text), $q->votes_count, $q->status === QaQuestion::ANSWERED ? 'Répondue' : ($q->status === QaQuestion::PENDING ? 'En attente' : 'Publiée'), self::safe($q->author_name ?? '')];
            }
            $sheets[] = new ArraySheet('Q&R', $qa);
        }

        return $sheets;
    }

    /** Une ligne par participant (P1, P2…), une colonne par question. Texte masqué par l'animateur : exclu. */
    private function perRespondent(bool $named): array
    {
        $s = $this->survey;
        $items = $s->items()->with('options')->get();
        $head = array_merge(['Participant'], $named ? ['Nom'] : [], $items->map(fn ($i, $k) => 'Q'.($k + 1))->all());
        $people = $s->respondents()->orderBy('id')->get();
        $rows = [$head];

        $values = DB::table('survey_responses as r')->join('survey_response_values as v', 'v.response_id', '=', 'r.id')
            ->whereIn('r.item_id', $items->pluck('id'))->where('r.hidden', false)
            ->select('r.respondent_id', 'r.item_id', 'v.option_id', 'v.number', 'v.text')->orderBy('v.id')->get()->groupBy('respondent_id');
        $labels = $items->flatMap(fn ($i) => $i->options->mapWithKeys(fn ($o) => [$o->id => $o->label]));

        foreach ($people as $k => $p) {
            $byItem = ($values[$p->id] ?? collect())->groupBy('item_id');
            $line = ['P'.($k + 1)];
            if ($named) {
                $line[] = self::safe($p->displayName() ?? '');
            }
            foreach ($items as $item) {
                $line[] = self::safe(($byItem[$item->id] ?? collect())->map(fn ($v) => $v->option_id ? ($labels[$v->option_id] ?? '') : ($v->number ?? $v->text))->implode(' ; '));
            }
            $rows[] = $line;
        }

        return $rows;
    }
}
