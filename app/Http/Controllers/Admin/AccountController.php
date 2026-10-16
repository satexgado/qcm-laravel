<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * Comptes des formateurs : tous ont les mêmes droits. « Mot de passe oublié » reste la commande `qcm:make-admin` sur le PC
 * serveur (l'application est hors ligne et l'espace formateur n'est ouvert qu'à ce PC).
 */
class AccountController extends Controller
{
    private const MIN_PASSWORD = 12;

    /** Empreinte stockée en session : un changement de mot de passe ferme toutes les autres sessions (voir AdminIdleTimeout). */
    public static function stamp(User $user): string
    {
        return hash('sha256', (string) $user->password);
    }

    private function passwordRules(): array
    {
        return ['required', 'string', 'min:'.self::MIN_PASSWORD, 'confirmed'];
    }

    private const MESSAGES = [
        'password.min' => 'Le mot de passe doit contenir au moins 12 caractères.',
        'password.confirmed' => 'La confirmation ne correspond pas au mot de passe.',
        'password.required' => 'Saisissez un mot de passe.',
        'email.unique' => 'Un compte existe déjà avec cette adresse e-mail.',
        'email.email' => "L'adresse e-mail n'est pas valide.",
        'name.required' => 'Saisissez le nom du formateur.',
    ];

    public function index()
    {
        return view('admin.accounts', ['users' => User::orderBy('name')->get(), 'me' => Auth::id()]);
    }

    public function store(Request $request)
    {
        $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);   // l'identifiant ne tient pas compte de la casse
        $d = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:120', fn ($a, $v, $fail) => User::whereRaw('lower(email) = ?', [mb_strtolower((string) $v)])->exists() ? $fail(self::MESSAGES['email.unique']) : null],
            'password' => $this->passwordRules(),
        ], self::MESSAGES);

        $user = User::create(['name' => trim($d['name']), 'email' => $d['email'], 'password' => Hash::make($d['password'])]);
        Audit::log('account_created', $user->email, ['name' => $user->name]);

        return back()->with('status', "Compte créé pour {$user->name} ({$user->email}).");
    }

    /** Changer MON mot de passe (mot de passe actuel exigé). */
    public function changePassword(Request $request)
    {
        $me = $request->user();
        $key = 'account-pwd:'.$me->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['current_password' => 'Trop d\'essais. Réessayez dans '.(int) ceil(RateLimiter::availableIn($key) / 60).' minute(s).'], 'password');
        }

        $d = $request->validateWithBag('password', ['current_password' => ['required', 'string'], 'password' => $this->passwordRules()], self::MESSAGES + ['current_password.required' => 'Saisissez votre mot de passe actuel.']);
        if (! Hash::check($d['current_password'], $me->password)) {
            RateLimiter::hit($key, 600);

            return back()->withErrors(['current_password' => 'Le mot de passe actuel est incorrect.'], 'password');
        }
        if (Hash::check($d['password'], $me->password)) {
            return back()->withErrors(['password' => 'Le nouveau mot de passe doit être différent de l\'actuel.'], 'password');
        }
        RateLimiter::clear($key);

        $me->forceFill(['password' => Hash::make($d['password'])])->save();
        $request->session()->put('pwd_stamp', self::stamp($me->fresh()));   // cette session reste ouverte, les autres sont fermées
        Audit::log('password_changed', $me->email);

        return back()->with('status', 'Votre mot de passe a été changé. Les autres sessions ouvertes avec ce compte ont été fermées.');
    }

    /** Réinitialiser le mot de passe d'UN AUTRE formateur. */
    public function reset(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return back()->with('status', 'Pour votre propre compte, utilisez « Changer mon mot de passe ».');
        }
        $d = $request->validate(['password' => $this->passwordRules()], self::MESSAGES);

        $user->forceFill(['password' => Hash::make($d['password'])])->save();
        Audit::log('password_reset', $user->email);

        return back()->with('status', "Mot de passe de {$user->name} réinitialisé : ses sessions ouvertes ont été fermées.");
    }

    public function destroy(Request $request, User $user)
    {
        if ($user->id === $request->user()->id) {
            return back()->with('status', 'Vous ne pouvez pas supprimer votre propre compte.');
        }
        if (User::count() <= 1) {
            return back()->with('status', 'Impossible de supprimer le dernier compte formateur.');
        }
        $email = $user->email;
        $user->delete();
        Audit::log('account_deleted', $email);

        return back()->with('status', "Compte {$email} supprimé.");
    }
}
