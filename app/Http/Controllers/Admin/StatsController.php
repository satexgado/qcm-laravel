<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;

class StatsController extends Controller
{
    public function index()
    {
        $done = Attempt::where('status', Attempt::DONE);
        $n = (clone $done)->count();
        $threshold = (int) Setting::get('threshold');
        $fmt = fn ($x) => str_replace('.', ',', (string) round($x, 1));

        $kpis = [
            ['label' => 'Participants', 'value' => (clone $done)->distinct('participant_id')->count('participant_id')],
            ['label' => 'Tentatives terminées', 'value' => $n],
            ['label' => 'Moyenne', 'value' => $n ? $fmt((clone $done)->avg('score')).' / '.config('qcm.questions_per_attempt') : '—'],
            ['label' => 'Note minimale', 'value' => $n ? (clone $done)->min('score').' / '.config('qcm.questions_per_attempt') : '—'],
            ['label' => 'Note maximale', 'value' => $n ? (clone $done)->max('score').' / '.config('qcm.questions_per_attempt') : '—'],
            ['label' => 'Taux de réussite', 'value' => $n ? round((clone $done)->where('admis', true)->count() / $n * 100).' %' : '—'],
            ['label' => 'Durée moyenne', 'value' => $n ? $this->dur((float) (clone $done)->avg('duration_sec')) : '—'],
        ];

        $hist = []; $themeStats = []; $missed = [];
        if ($n) {
            $bins = array_fill(0, 10, 0);
            foreach ((clone $done)->pluck('score') as $s) {
                $bins[min(9, intdiv((int) $s, 2))]++;
            }
            $max = max(1, ...$bins);
            $passScore = $threshold / 100 * 20;
            foreach ($bins as $i => $c) {
                $hist[] = ['label' => $i === 9 ? '18–20' : ($i * 2).'–'.($i * 2 + 1), 'count' => $c, 'h' => $c / $max * 100, 'pass' => $i * 2 >= $passScore];
            }

            $perQuestion = DB::table('attempt_questions as aq')
                ->join('attempts as a', 'a.id', '=', 'aq.attempt_id')
                ->join('questions as q', 'q.id', '=', 'aq.question_id')
                ->join('themes as t', 't.id', '=', 'q.theme_id')
                ->where('a.status', Attempt::DONE)
                ->groupBy('q.id', 'q.code', 'q.text', 't.name')
                ->selectRaw('q.code, q.text, t.name as theme, count(*) as n, sum(case when aq.is_correct = 1 then 1 else 0 end) as ok')
                ->get();

            $missed = $perQuestion->map(fn ($r) => [
                'code' => $r->code, 'text' => $r->text, 'fail' => (int) round(($r->n - $r->ok) / $r->n * 100),
                'meta' => $r->theme.' · '.($r->n - $r->ok).' erreur(s) sur '.$r->n.' présentation(s)', 'n' => $r->n,
            ])->sortBy([['fail', 'desc'], ['n', 'desc']])->take(10)->values()->all();

            $themeStats = $perQuestion->groupBy('theme')->map(function ($rows, $theme) use ($threshold) {
                $p = (int) round($rows->sum('ok') / $rows->sum('n') * 100);

                return ['theme' => $theme, 'pct' => $p, 'ok' => $p >= $threshold];
            })->sortBy('pct')->values()->all();
        }

        return view('admin.stats', compact('kpis', 'n', 'hist', 'missed', 'themeStats'));
    }

    private function dur(float $sec): string
    {
        $sec = max(0, (int) round($sec));

        return intdiv($sec, 60).' min '.str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT).' s';
    }
}
