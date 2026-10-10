<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Services\TypeFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public function index(Request $request)
    {
        $filter = TypeFilter::normalize($request->query('type'));
        $single = TypeFilter::singleType($filter); // seuil unique seulement si un seul type est sélectionné
        $threshold = $single?->threshold();

        $done = Attempt::where('status', Attempt::DONE);
        TypeFilter::apply($done, $filter, 'type');
        $n = (clone $done)->count();
        $fmt = fn ($x) => str_replace('.', ',', (string) round($x, 1));

        // Le nombre de questions peut avoir changé entre deux sessions : "/N" seulement si toutes les tentatives ont le même total, sinon en %.
        $totals = (clone $done)->distinct()->pluck('total');
        $same = $totals->count() === 1 ? (int) $totals->first() : null;
        $sc = fn ($col, $agg) => $same ? $fmt((clone $done)->$agg('score')).' / '.$same : $fmt((clone $done)->$agg('pct')).' %';

        $kpis = [
            ['label' => 'Participants', 'value' => (clone $done)->distinct('participant_id')->count('participant_id')],
            ['label' => 'Tentatives terminées', 'value' => $n],
            ['label' => 'Moyenne', 'value' => $n ? $sc('score', 'avg') : '—'],
            ['label' => 'Note minimale', 'value' => $n ? $sc('score', 'min') : '—'],
            ['label' => 'Note maximale', 'value' => $n ? $sc('score', 'max') : '—'],
            ['label' => 'Taux de réussite', 'value' => $n ? round((clone $done)->where('admis', true)->count() / $n * 100).' %' : '—'],
            ['label' => 'Durée moyenne', 'value' => $n ? $this->dur((float) (clone $done)->avg('duration_sec')) : '—'],
        ];

        $hist = []; $themeStats = []; $missed = [];
        if ($n) {
            $bins = array_fill(0, 10, 0);
            foreach ((clone $done)->pluck('pct') as $p) {
                $bins[min(9, intdiv((int) $p, 10))]++;
            }
            $max = max(1, ...$bins);
            foreach ($bins as $i => $c) {
                $hist[] = ['label' => $i === 9 ? '90–100' : ($i * 10).'–'.($i * 10 + 9), 'count' => $c, 'h' => $c / $max * 100, 'pass' => $threshold === null ? null : $i * 10 >= $threshold];
            }

            $perQuestion = DB::table('attempt_questions as aq')
                ->join('attempts as a', 'a.id', '=', 'aq.attempt_id')
                ->join('questions as q', 'q.id', '=', 'aq.question_id')
                ->join('themes as t', 't.id', '=', 'q.theme_id')
                ->where('a.status', Attempt::DONE)
                ->tap(fn ($q) => TypeFilter::apply($q, $filter, 'a.type'))
                ->groupBy('q.id', 'q.code', 'q.text', 't.name')
                ->selectRaw('q.code, q.text, t.name as theme, count(*) as n, sum(coalesce(aq.points, case when aq.is_correct = 1 then 1.0 else 0.0 end)) as ok')
                ->get();

            $missed = $perQuestion->map(fn ($r) => [
                'code' => $r->code, 'text' => $r->text, 'fail' => (int) round(($r->n - $r->ok) / $r->n * 100),
                'meta' => $r->theme.' · '.\App\Services\Scorer::format($r->n - $r->ok).' point(s) perdu(s) sur '.$r->n.' présentation(s)', 'n' => $r->n,
            ])->sortBy([['fail', 'desc'], ['n', 'desc']])->take(10)->values()->all();

            $themeStats = $perQuestion->groupBy('theme')->map(function ($rows, $theme) use ($threshold) {
                $p = (int) round($rows->sum('ok') / $rows->sum('n') * 100);

                return ['theme' => $theme, 'pct' => $p, 'ok' => $threshold === null ? null : $p >= $threshold];
            })->sortBy('pct')->values()->all();
        }

        return view('admin.stats', compact('kpis', 'n', 'hist', 'missed', 'themeStats', 'filter')+['typeOptions' => TypeFilter::options(), 'single' => $single]);
    }

    private function dur(float $sec): string
    {
        $sec = max(0, (int) round($sec));

        return intdiv($sec, 60).' min '.str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT).' s';
    }
}
