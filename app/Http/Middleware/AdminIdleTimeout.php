<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Déconnecte le formateur après N minutes sans action (PC laissé ouvert dans la salle). Chaque requête admin prolonge la session. */
class AdminIdleTimeout
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = Setting::adminIdleMinutes();
        $last = $request->session()->get('admin_last_activity');

        if (Auth::check() && $last !== null && now()->timestamp - $last > $limit * 60) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('admin.login')->with('status', "Session fermée après {$limit} minutes d'inactivité : reconnectez-vous.");
        }
        // Mot de passe changé ou réinitialisé ailleurs : cette session n'est plus valable.
        if (Auth::check()) {
            $stamp = $request->session()->get('pwd_stamp');
            if ($stamp === null) {
                $request->session()->put('pwd_stamp', \App\Http\Controllers\Admin\AccountController::stamp(Auth::user()));   // session antérieure à cette fonction
            } elseif (! hash_equals($stamp, \App\Http\Controllers\Admin\AccountController::stamp(Auth::user()))) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return redirect()->route('admin.login')->with('status', 'Le mot de passe de ce compte a été modifié : reconnectez-vous.');
            }
        }
        $request->session()->put('admin_last_activity', now()->timestamp);

        return $next($request);
    }
}