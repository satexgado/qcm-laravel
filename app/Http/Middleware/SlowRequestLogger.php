<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Journalise (niveau warning) toute requête plus lente que `qcm.slow_ms` (défaut 300 ms ; 0 = désactivé) :
 * permet de repérer les vrais points chauds pendant une session, sans outil externe.
 */
class SlowRequestLogger
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $limit = (int) config('qcm.slow_ms', 300);
        if ($limit <= 0 || ! defined('LARAVEL_START')) {
            return;
        }
        $ms = (int) round((microtime(true) - LARAVEL_START) * 1000);
        if ($ms >= $limit) {
            // Route sans jeton de tentative dans le journal (le jeton donne accès à un test).
            $path = preg_replace('#^attempt/[^/]+#', 'attempt/{token}', $request->path());
            Log::warning("Requête lente : {$request->method()} /{$path} → {$response->getStatusCode()} en {$ms} ms");
        }
    }
}
