<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Services\AttemptReport;
use App\Services\InvitationService;
use App\Services\NameNormalizer;
use App\Services\ResultPdf;
use App\Services\TypeFilter;
use Illuminate\Http\Request;

class ResultsController extends Controller
{
    private const SORTS = [
        'nom' => 'participants.nom', 'prenom' => 'participants.prenom', 'type' => 'attempts.type', 'date' => 'attempts.started_at', 'n' => 'attempts.number',
        'score' => 'attempts.score', 'pct' => 'attempts.pct', 'statut' => 'statut_rank', 'duree' => 'attempts.duration_sec', 'mode' => 'attempts.submit_mode', 'sorties' => 'attempts.leave_count',
    ];

    public function index(Request $request)
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'type' => ['nullable', 'string'], 'status' => ['nullable', 'in:all,admis,non,encours'],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'],
            'sort' => ['nullable', 'in:'.implode(',', array_keys(self::SORTS))], 'dir' => ['nullable', 'in:asc,desc'],
        ]);
        $sort = $f['sort'] ?? 'date';
        $dir = $f['dir'] ?? 'desc';
        $status = $f['status'] ?? 'all';
        $type = TypeFilter::normalize($f['type'] ?? null);

        $query = Attempt::query()->leftJoin('participants', 'participants.id', '=', 'attempts.participant_id')
            ->select('attempts.*')
            ->selectRaw("CASE WHEN attempts.status = 'en_cours' THEN 0 WHEN attempts.admis = 1 THEN 2 ELSE 1 END as statut_rank")
            ->with(['participant', 'invitation']);
        TypeFilter::apply($query, $type);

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
            'attempts' => $attempts, 'typeOptions' => TypeFilter::options(), 'filters' => ['q' => $f['q'] ?? '', 'type' => $type, 'status' => $status, 'from' => $f['from'] ?? '', 'to' => $f['to'] ?? ''],
            'sort' => $sort, 'dir' => $dir, 'doneCount' => tap(Attempt::where('status', Attempt::DONE), fn ($q) => TypeFilter::apply($q, $type, 'type'))->count(),
        ]);
    }

    public function show(Attempt $attempt)
    {
        $attempt->load('participant');

        $end = ($attempt->ended_at ?? now())->getTimestampMs();
        $leaves = \App\Services\AttemptEventSummary::compute($attempt->id, $attempt->started_at->getTimestampMs(), $end);

        $ctl = app(\App\Services\AttemptAdmin::class);

        return view('admin.detail', [
            'attempt' => $attempt, 'items' => AttemptReport::items($attempt), 'leaves' => $leaves,
            'canAddTime' => $ctl->canAddTime($attempt), 'canReopen' => $ctl->canReopen($attempt), 'reopenWindow' => $ctl->reopenWindow(),
            'reopenUntil' => $attempt->ended_at && $ctl->reopenWindow() > 0 ? $attempt->ended_at->copy()->addMinutes($ctl->reopenWindow()) : null,
        ]);
    }

    public function pdf(Attempt $attempt, ResultPdf $pdf)
    {
        abort_if($attempt->isOpen(), 404);

        return $pdf->download($attempt);
    }

    public function certificate(Attempt $attempt, \App\Services\CertificatePdf $pdf)
    {
        abort_unless($attempt->canHaveCertificate(), 404);

        return $pdf->download($attempt);
    }

    /** « Nouvelle convocation » : crée une convocation en attente pour ce candidat et ce type, puis affiche son code. */
    public function reinvite(Request $request, Attempt $attempt, InvitationService $invitations)
    {
        abort_if($attempt->type->isTraining() || ! $attempt->participant, 404);

        try {
            $invitation = $invitations->createFor($attempt->participant, $attempt->type, $request->user());
        } catch (\Illuminate\Validation\ValidationException $e) { // convocation déjà en attente : on l'affiche
            return redirect()->route('admin.invitations')->withErrors($e->errors());
        }

        return redirect()->route('admin.invitations', ['highlight' => $invitation->id])
            ->with('status', 'Nouvelle convocation créée pour '.$attempt->participant->fullName().' ('.$attempt->type->label().').');
    }
}