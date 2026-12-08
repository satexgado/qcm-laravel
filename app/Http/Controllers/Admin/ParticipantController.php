<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Participant;
use App\Services\InvitationService;
use Illuminate\Http\Request;

class ParticipantController extends Controller
{
    /** Corrige le nom / prénom d'un candidat (faute de frappe, accent, inversion). */
    public function update(Request $request, Participant $participant, InvitationService $service)
    {
        $d = $request->validate([
            'nom' => ['required', 'string', 'max:80'], 'prenom' => ['required', 'string', 'max:80'],
        ], ['nom.required' => 'Veuillez saisir le nom.', 'prenom.required' => 'Veuillez saisir le prénom.']);

        $service->rename($participant, $d['nom'], $d['prenom']);

        return back()->with('status', 'Candidat renommé : '.$participant->fullName().'.');
    }
}
