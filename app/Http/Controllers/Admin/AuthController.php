<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function show()
    {
        return Auth::check() ? redirect()->route('admin.results') : view('admin.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']], [
            'email.required' => "Veuillez saisir l'adresse e-mail.",
            'email.email' => "L'adresse e-mail n'est pas valide.",
            'password.required' => 'Veuillez saisir le mot de passe.',
        ]);

        // Limite globale par adresse (essais sur des adresses e-mail différentes) : 15 échecs / 10 min.
        $ipKey = 'admin-login-ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 15)) {
            $min = (int) ceil(RateLimiter::availableIn($ipKey) / 60);

            return back()->withInput($request->only('email'))->withErrors(['password' => "Trop d'essais depuis cet appareil. Réessayez dans {$min} minute(s)."]);
        }

        $key = 'admin-login:'.mb_strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $min = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->withInput($request->only('email'))->withErrors(['password' => "Trop d'essais. Réessayez dans {$min} minute(s)."]);
        }

        if (! Auth::attempt($data)) {
            RateLimiter::hit($key, 300);
            RateLimiter::hit($ipKey, 600);

            return back()->withInput($request->only('email'))->withErrors(['password' => 'Identifiants incorrects.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();
        $request->session()->put('admin_last_activity', now()->timestamp);

        return redirect()->intended(route('admin.results'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home');
    }
}
