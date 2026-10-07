<?php

namespace App\Http\Controllers;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Services\AttemptService;
use App\Services\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ParticipantController extends Controller
{
    public function home(Request $request, AttemptService $attempts)
    {
        // Test en cours dans cette session (entraînement ou évaluation) : proposer de le reprendre.
        $resume = null;
        $tokens = (array) $request->session()->get('attempt_tokens', []);
        if ($tokens) {
            foreach (Attempt::whereIn('token', $tokens)->where('status', Attempt::OPEN)->latest('id')->get() as $a) {
                if ($attempts->closeIfExpired($a)->isOpen()) {
                    $resume = $a;
                    break;
                }
            }
        }

        $showAdmin = ! \App\Models\Setting::adminLocalOnly() || app(\App\Services\NetworkInfo::class)->isLocalRequest($request->server('REMOTE_ADDR'));

        return view('participant.home', ['training' => TestType::Entrainement, 'resume' => $resume, 'showAdmin' => $showAdmin]);
    }

    /** Évaluation sur convocation : le code personnel identifie le candidat ET le type de test. */
    public function evaluation(Request $request, AttemptService $attempts, InvitationService $invitations)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:40']], [
            'code.required' => 'Veuillez saisir votre code personnel.',
        ]);

        // Anti-bruteforce : 8 codes erronés / 5 min par adresse IP.
        $throttleKey = 'access-code:'.$request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 8)) {
            $min = (int) ceil(RateLimiter::availableIn($throttleKey) / 60);

            return back()->withErrors(['code' => "Trop d'essais. Réessayez dans {$min} minute(s)."]);
        }

        $invitation = $invitations->resolve($data['code']);
        if (! $invitation) {
            RateLimiter::hit($throttleKey, 300);

            return back()->withErrors(['code' => 'Code inconnu. Vérifiez le code communiqué par votre formateur.']);
        }
        RateLimiter::clear($throttleKey);

        if ($invitation->revoked_at) {
            return back()->withErrors(['code' => "Cette convocation a été annulée. Contactez le formateur."]);
        }

        $attempt = $invitation->attempt;
        if ($attempt) {
            $attempt = $attempts->closeIfExpired($attempt);
            if ($attempt->isOpen()) { // reprise d'une évaluation interrompue
                return $this->enter($request, $attempt)->with('status', 'Reprise de votre évaluation en cours.');
            }

            return back()->withErrors(['code' => 'Ce code a déjà été utilisé. Si vous devez repasser le test, demandez une nouvelle convocation au formateur.']);
        }

        return $this->enter($request, $attempts->start($invitation->participant, $invitation->type, $invitation));
    }

    /** Entraînement libre : aucune saisie, aucun participant, jamais bloqué. */
    public function training(Request $request, AttemptService $attempts)
    {
        $key = 'training:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 30)) {
            $min = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->withErrors(['training' => "Trop de démarrages d'entraînement. Réessayez dans {$min} minute(s)."]);
        }
        RateLimiter::hit($key, 600);

        return $this->enter($request, $attempts->start(null, TestType::Entrainement));
    }

    private function enter(Request $request, Attempt $attempt)
    {
        $request->session()->regenerate();
        $request->session()->push('attempt_tokens', $attempt->token);

        return redirect()->route('attempt.show', $attempt->token);
    }
}
