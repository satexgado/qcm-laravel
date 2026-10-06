<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\Participant;
use App\Services\AttemptReport;
use App\Services\NameNormalizer;
use App\Services\ResultPdf;
use Illuminate\Http\Request;

class ResultsController extends Controller
{
    private const SORTS = [
        'nom' => 'participants.nom', 'prenom' => 'participants.prenom', 'date' => 'attempts.started_at', 'n' => 'attempts.number',
        'score' => 'attempts.score', 'pct' => 'attempts.pct', 'statut' => 'statut_rank', 'duree' => 'attempts.duration_sec', 'mode' => 'attempts.submit_mode',
    ];

    public function index(Request $request)
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:all,admis,non,encours'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'sort' => ['nullable', 'in:'.implode(',', array_keys(self::SORTS))], 'dir' => ['nullable', 'in:asc,desc'],
        ]);
        $sort = $f['sort'] ?? 'date';
        $dir = $f['dir'] ?? 'desc';
        $status = $f['status'] ?? 'all';

        $query = Attempt::query()->join('participants', 'participants.id', '=', 'attempts.participant_id')
            ->select('attempts.*')
            ->selectRaw("CASE WHEN attempts.status = 'en_cours' THEN 0 WHEN attempts.admis = 1 THEN 2 ELSE 1 END as statut_rank")
            ->with('participant');

        if (! empty($f['q'])) {
            $like = '%'.addcslashes(NameNormalizer::norm($f['q']), '%_\\').'%';
            $query->where('participants.key', 'like', $like);
        }
        match ($status) {
            'admis' => $query->where('attempts.status', Attempt::DONE)->where('attempts.admis', true),
            'non' => $query->where('attempts.status', Attempt::DONE)->where('attempts.admis', false),
            'encours' => $query->where('attempts.status', Attempt::OPEN),
            default => null,
        };
        if (! empty($f['from'])) {
            $query->whereDate('attempts.started_at', '>=', $f['from']);
        }
        if (! empty($f['to'])) {
            $query->whereDate('attempts.started_at', '<=', $f['to']);
        }

        $attempts = $query->orderBy(self::SORTS[$sort], $dir)->orderBy('attempts.id', 'desc')->paginate(50)->withQueryString();

        return view('admin.results', [
            'attempts' => $attempts, 'filters' => ['q' => $f['q'] ?? '', 'status' => $status, 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'sort' => $sort, 'dir' => $dir, 'doneCount' => Attempt::where('status', Attempt::DONE)->count(),
        ]);
    }

    public function show(Attempt $attempt)
    {
        $attempt->load('participant');

        return view('admin.detail', ['attempt' => $attempt, 'items' => AttemptReport::items($attempt)]);
    }

    public function pdf(Attempt $attempt, ResultPdf $pdf)
    {
        abort_if($attempt->isOpen(), 404);

        return $pdf->download($attempt);
    }

    public function authorizeRetry(Participant $participant)
    {
        $participant->update(['retry_authorized' => true]);

        return back()->with('status', 'Nouvelle tentative autorisée pour '.$participant->prenom.' '.$participant->nom.'.');
    }
}
