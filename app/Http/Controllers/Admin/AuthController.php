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

        $key = 'admin-login:'.mb_strtolower($data['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            $min = (int) ceil(RateLimiter::availableIn($key) / 60);

            return back()->withInput($request->only('email'))->withErrors(['password' => "Trop d'essais. Réessayez dans {$min} minute(s)."]);
        }

        if (! Auth::attempt($data)) {
            RateLimiter::hit($key, 300);

            return back()->withInput($request->only('email'))->withErrors(['password' => 'Identifiants incorrects.']);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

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
