<?php

namespace App\Http\Controllers\Admin;

use App\Enums\TestType;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Services\InvitationService;
use App\Services\NameNormalizer;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InvitationController extends Controller
{
    private function evaluationTypes(): array
    {
        return array_map(fn (TestType $t) => $t->value, TestType::evaluations());
    }

    public function index(Request $request)
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', ...array_keys(Invitation::STATUS_LABELS)])],
            'type' => ['nullable', Rule::in(['all', ...$this->evaluationTypes()])],
        ]);
        $status = $f['status'] ?? 'all';
        $type = $f['type'] ?? 'all';

        $query = Invitation::query()->with(['participant', 'attempt'])->latest('id');
        if ($type !== 'all') {
            $query->where('type', $type);
        }
        if (! empty($f['q'])) {
            $q = $f['q'];
            $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $q));
            $like = '%'.addcslashes(NameNormalizer::norm($q), '%_\\').'%';
            $query->where(function ($w) use ($like, $code) {
                $w->whereHas('participant', fn ($p) => $p->where('key', 'like', $like));
                if ($code !== '') {
                    $w->orWhere('code', 'like', '%'.substr($code, 0, 5).'%'.substr($code, 5).'%');
                }
            });
        }
        match ($status) {
            Invitation::REVOKED => $query->whereNotNull('revoked_at'),
            Invitation::USED => $query->whereNull('revoked_at')->whereHas('attempt', fn ($a) => $a->where('status', 'termine')),
            Invitation::IN_PROGRESS => $query->whereNull('revoked_at')->whereHas('attempt', fn ($a) => $a->where('status', 'en_cours')),
            Invitation::PENDING => $query->whereNull('revoked_at')->whereDoesntHave('attempt'),
            default => null,
        };

        return view('admin.invitations', [
            'invitations' => $query->paginate(50)->withQueryString(),
            'filters' => ['q' => $f['q'] ?? '', 'status' => $status, 'type' => $type],
            'types' => TestType::evaluations(),
            'highlight' => array_map('intval', (array) ($request->session()->get('highlight') ?? [$request->query('highlight')])),
        ]);
    }

    public function store(Request $request, InvitationService $service)
    {
        $d = $request->validate([
            'nom' => ['required', 'string', 'max:80'], 'prenom' => ['required', 'string', 'max:80'],
            'type' => ['required', Rule::in($this->evaluationTypes())],
        ], ['nom.required' => 'Veuillez saisir le nom.', 'prenom.required' => 'Veuillez saisir le prénom.', 'type.*' => "Choisissez un type d'évaluation."]);

        $invitation = $service->create($d['nom'], $d['prenom'], TestType::from($d['type']), $request->user());

        return redirect()->route('admin.invitations')->with('highlight', [$invitation->id])
            ->with('status', 'Convocation créée pour '.$invitation->participant->fullName().' : code '.$invitation->code);
    }

    public function batch(Request $request, InvitationService $service)
    {
        $d = $request->validate([
            'lines' => ['required', 'string', 'max:20000'], 'type' => ['required', Rule::in($this->evaluationTypes())],
        ], ['lines.required' => 'Saisissez au moins un candidat (une ligne par candidat).', 'type.*' => "Choisissez un type d'évaluation."]);

        $result = $service->createBatch($d['lines'], TestType::from($d['type']), $request->user());

        return redirect()->route('admin.invitations')
            ->with('highlight', array_map(fn ($i) => $i->id, $result['created']))
            ->with('skipped', $result['skipped'])
            ->with('status', count($result['created']).' convocation(s) créée(s)'.($result['skipped'] ? ', '.count($result['skipped']).' ligne(s) ignorée(s)' : '').'.');
    }

    /** Annule une convocation non terminée : le code ne permet plus de démarrer ni de reprendre. */
    public function revoke(Invitation $invitation, InvitationService $service)
    {
        if (in_array($invitation->status(), [Invitation::USED, Invitation::REVOKED], true)) {
            return back()->with('status', 'Cette convocation ne peut plus être annulée.');
        }
        $service->revoke($invitation);

        return back()->with('status', 'Convocation '.$invitation->code.' annulée.');
    }

    /** Supprime une convocation qui n'a donné lieu à aucune tentative. */
    public function destroy(Invitation $invitation)
    {
        if ($invitation->attempt()->exists()) {
            return back()->with('status', 'Impossible de supprimer une convocation déjà utilisée (annulez-la à la place).');
        }
        $invitation->delete();

        return back()->with('status', 'Convocation supprimée.');
    }
}
