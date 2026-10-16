<?php

namespace App\Http\Controllers;

use App\Enums\TestType;
use App\Models\Attempt;
use App\Models\Setting;
use App\Services\AttemptService;
use App\Services\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ParticipantController extends Controller
{
    private const LOCKED_MESSAGE = 'Les départs sont verrouillés par le formateur : patientez, il vous donnera le signal.';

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

        if (Setting::startsLocked()) {   // le formateur donne le signal de départ : les reprises restent possibles, pas les nouveaux départs
            return back()->withErrors(['code' => self::LOCKED_MESSAGE]);
        }

        return $this->enter($request, $attempts->start($invitation->participant, $invitation->type, $invitation));
    }

    /**
     * Lien personnel (QR code) : n'ouvre PAS le test, il affiche seulement une confirmation. Le démarrage reste un POST
     * (/evaluation) : un aperçu de lien ou un double scan ne consomme donc pas le code et ne lance pas le chrono.
     */
    public function link(Request $request, string $code, AttemptService $attempts, InvitationService $invitations)
    {
        $throttleKey = 'access-code:'.$request->ip();
        $error = null;
        $invitation = null;

        if (RateLimiter::tooManyAttempts($throttleKey, 8)) {
            $error = "Trop d'essais. Réessayez dans ".(int) ceil(RateLimiter::availableIn($throttleKey) / 60).' minute(s).';
        } elseif (! ($invitation = $invitations->resolve($code))) {
            RateLimiter::hit($throttleKey, 300);
            $error = 'Code inconnu. Vérifiez le QR code ou le code communiqué par votre formateur.';
        } elseif ($invitation->revoked_at) {
            $error = 'Cette convocation a été annulée. Contactez le formateur.';
        } else {
            $resume = false;
            if ($invitation->attempt) {
                $resume = $attempts->closeIfExpired($invitation->attempt)->isOpen();
                if (! $resume) {
                    $error = 'Ce code a déjà été utilisé. Si vous devez repasser le test, demandez une nouvelle convocation au formateur.';
                }
            } elseif (Setting::startsLocked()) {
                $error = self::LOCKED_MESSAGE;
            }
        }

        return response()->view('participant.link', [
            'error' => $error, 'invitation' => $error ? null : $invitation, 'resume' => ! $error && ($resume ?? false),
        ])->header('Cache-Control', 'no-store');
    }

    /** Entraînement libre : aucune saisie, aucun participant, jamais bloqué. */
    public function training(Request $request, AttemptService $attempts)
    {
        if (Setting::startsLocked()) {
            return back()->withErrors(['training' => self::LOCKED_MESSAGE]);
        }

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
