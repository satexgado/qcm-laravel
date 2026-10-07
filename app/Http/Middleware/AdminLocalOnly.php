<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Services\NetworkInfo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace formateur réservé au PC serveur (option activée par défaut) : les participants sont sur le même réseau, ils ne doivent
 * même pas pouvoir atteindre la page de connexion.
 *
 * « Local » = adresse de retour 127.0.0.1 / ::1 OU l'une des adresses du PC lui-même (ouvrir http://192.168.x.x/admin DEPUIS le
 * serveur donne cette adresse comme origine). L'origine est lue dans REMOTE_ADDR uniquement : AUCUNE confiance dans
 * X-Forwarded-For, Forwarded, X-Real-IP, Client-IP… (n'importe quel téléphone peut les écrire).
 */
class AdminLocalOnly
{
    public function __construct(private NetworkInfo $net)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (Setting::adminLocalOnly() && ! $this->net->isLocalRequest($request->server('REMOTE_ADDR'))) {
            return response()->view('errors.admin-local', [], 403);
        }

        return $next($request);
    }
}