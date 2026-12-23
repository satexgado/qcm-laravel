<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Agrégats des réponses : un nombre CONSTANT de requêtes groupées, quel que soit le nombre de questions ou de participants.
 * `forItems` ne renvoie que des totaux (sans texte libre ni nom) : c'est ce que le public a le droit de voir.
 */
class SurveyResults
{
    public const WORDS_TOP = 40;
    public const TEXTS_MAX = 500;

    /**
     * @param  Collection<int, SurveyItem>  $items
     * @return array<int, array<string, mixed>> résultats par id de question
     */
    public static function forItems(Collection $items, bool $withTexts = false, bool $withNames = false): array
    {
        $ids = $items->pluck('id')->all();
        if ($ids === []) {
            return [];
        }
        $count = DB::table('survey_responses')->whereIn('item_id', $ids)->selectRaw('item_id, count(*) c')->groupBy('item_id')->pluck('c', 'item_id');

        $opts = DB::table('survey_response_values as v')->join('survey_responses as r', 'r.id', '=', 'v.response_id')
            ->whereIn('r.item_id', $ids)->whereNotNull('v.option_id')
            ->selectRaw('r.item_id, v.option_id, count(*) c')->groupBy('r.item_id', 'v.option_id')->get()->groupBy('item_id');

        $scale = DB::table('survey_response_values as v')->join('survey_responses as r', 'r.id', '=', 'v.response_id')
            ->whereIn('r.item_id', $ids)->whereNotNull('v.number')
            ->selectRaw('r.item_id, v.number, count(*) c')->groupBy('r.item_id', 'v.number')->get()->groupBy('item_id');

        $wordItems = $items->where('type', SurveyItem::WORDS)->pluck('id')->all();
        $words = $wordItems === [] ? collect() : DB::table('survey_response_values as v')->join('survey_responses as r', 'r.id', '=', 'v.response_id')
            ->whereIn('r.item_id', $wordItems)->where('r.hidden', false)->whereNotNull('v.text_key')
            ->selectRaw('r.item_id, v.text_key, min(v.text) as word, count(*) c')->groupBy('r.item_id', 'v.text_key')->orderByDesc('c')->orderBy('word')->get()->groupBy('item_id');

        $texts = collect();
        if ($withTexts) {
            $textItems = $items->where('type', SurveyItem::TEXT)->pluck('id')->all();
            if ($textItems !== []) {
                $q = DB::table('survey_responses as r')->join('survey_response_values as v', 'v.response_id', '=', 'r.id')
                    ->leftJoin('survey_respondents as p', 'p.id', '=', 'r.respondent_id')
                    ->whereIn('r.item_id', $textItems)->whereNotNull('v.text')
                    ->selectRaw('r.id as response_id, r.item_id, r.hidden, v.text, r.created_at, p.first_name, p.last_name')
                    ->orderByDesc('r.id')->limit(self::TEXTS_MAX);
                $texts = $q->get()->groupBy('item_id');
            }
        }

        $out = [];
        foreach ($items as $item) {
            $n = (int) ($count[$item->id] ?? 0);
            $r = ['n' => $n];
            if ($item->hasChoices()) {
                $by = ($opts[$item->id] ?? collect())->pluck('c', 'option_id');
                $r['options'] = $item->options->map(fn ($o) => ['id' => $o->id, 'label' => $o->label, 'count' => (int) ($by[$o->id] ?? 0),
                    'pct' => $n ? (int) round(($by[$o->id] ?? 0) / $n * 100) : 0])->values()->all();
            } elseif ($item->type === SurveyItem::SCALE) {
                $by = ($scale[$item->id] ?? collect())->pluck('c', 'number');
                $dist = [];
                $sum = 0;
                for ($v = SurveyItem::SCALE_MIN; $v <= SurveyItem::SCALE_MAX; $v++) {
                    $dist[] = (int) ($by[$v] ?? 0);
                    $sum += $v * (int) ($by[$v] ?? 0);
                }
                $r['dist'] = $dist;
                $r['avg'] = $n ? round($sum / $n, 2) : null;
            } elseif ($item->type === SurveyItem::WORDS) {
                $r['words'] = ($words[$item->id] ?? collect())->take(self::WORDS_TOP)->map(fn ($w) => ['word' => $w->word, 'count' => (int) $w->c])->values()->all();
            } elseif ($item->type === SurveyItem::TEXT && $withTexts) {
                $r['texts'] = ($texts[$item->id] ?? collect())->map(fn ($t) => [
                    'id' => (int) $t->response_id, 'text' => $t->text, 'hidden' => (bool) $t->hidden,
                    'author' => $withNames ? (trim(($t->first_name ?? '').' '.($t->last_name ?? '')) ?: null) : null,
                ])->values()->all();
            }
            $out[$item->id] = $r;
        }

        return $out;
    }

    /** Vue d'ensemble du sondage : participants, terminés, et résultats complets par question (pour le formateur). */
    public static function forSurvey(Survey $s): array
    {
        $items = $s->items()->with('options')->get();
        $results = self::forItems($items, withTexts: true, withNames: $s->anonymity !== Survey::ANON);

        return [
            'respondents' => $s->respondents()->count(),
            'completed' => $s->respondents()->whereNotNull('completed_at')->count(),
            'items' => $items->map(fn ($i) => ['item' => $i] + ['result' => $results[$i->id]])->all(),
        ];
    }
}
