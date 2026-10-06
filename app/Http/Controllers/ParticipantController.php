<?php

namespace App\Http\Controllers;

use App\Models\Attempt;
use App\Models\Participant;
use App\Models\Setting;
use App\Services\AttemptService;
use App\Services\NameNormalizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class ParticipantController extends Controller
{
    public function home()
    {
        return view('participant.home');
    }

    public function start(Request $request, AttemptService $attempts)
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:80'],
            'prenom' => ['required', 'string', 'max:80'],
            'code' => ['required', 'string', 'max:100'],
        ], [
            'nom.required' => 'Veuillez saisir votre nom.',
            'prenom.required' => 'Veuillez saisir votre prénom.',
            'code.required' => "Veuillez saisir le code d'accès.",
        ]);

        // Anti-bruteforce du code d'accès : 8 échecs / 5 min par adresse IP.
        $throttleKey = 'access-code:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 8)) {
            $min = (int) ceil(RateLimiter::availableIn($throttleKey) / 60);

            return back()->withInput($request->only('nom', 'prenom'))
                ->withErrors(['code' => "Trop d'essais. Réessayez dans {$min} minute(s)."]);
        }

        $hash = Setting::get('access_code');
        if (! $hash || ! Hash::check(mb_strtolower(trim($data['code'])), $hash)) {
            RateLimiter::hit($throttleKey, 300);

            return back()->withInput($request->only('nom', 'prenom'))
                ->withErrors(['code' => $hash
                    ? "Code d'accès incorrect. Vérifiez le code communiqué par votre formateur."
                    : "Aucun code d'accès n'est encore configuré. Contactez le formateur."]);
        }
        RateLimiter::clear($throttleKey);

        $key = NameNormalizer::key($data['nom'], $data['prenom']);
        $participant = Participant::firstOrCreate(['key' => $key], [
            'nom' => NameNormalizer::norm($data['nom']),
            'prenom' => NameNormalizer::titleCase($data['prenom']),
        ]);

        // Tentative en cours : reprise.
        $open = $participant->attempts()->where('status', Attempt::OPEN)->latest('id')->first();
        if ($open) {
            $open = $attempts->closeIfExpired($open);
            if ($open->isOpen()) {
                return $this->enter($request, $open);
            }
        }

        // Déjà passé : bloqué tant que le formateur n'a pas autorisé une nouvelle tentative.
        if ($participant->attempts()->where('status', Attempt::DONE)->exists() && ! $participant->retry_authorized) {
            return view('participant.blocked', ['participant' => $participant]);
        }

        return $this->enter($request, $attempts->start($participant));
    }

    private function enter(Request $request, Attempt $attempt)
    {
        $request->session()->regenerate();
        $request->session()->push('attempt_tokens', $attempt->token);

        return redirect()->route('attempt.show', $attempt->token);
    }
}
