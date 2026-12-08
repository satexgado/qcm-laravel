<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->redirectGuestsTo(fn () => route('admin.login'));
        $middleware->appendToGroup('web', SecurityHeaders::class);
        $middleware->append(\App\Http\Middleware\SlowRequestLogger::class);
        // L'API du quiz (attempt/*) est protégée par le jeton de tentative (128 bits, secret), pas par la session :
        // une session expirée ou un jeton CSRF périmé après une longue pause ne doit JAMAIS faire perdre une réponse.
        $middleware->validateCsrfTokens(except: ['attempt/*']);
        // Le contrôle d'adresse (PC serveur) passe AVANT l'authentification : un téléphone n'est même pas redirigé vers la connexion.
        $middleware->prependToPriorityList(before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, prepend: App\Http\Middleware\AdminLocalOnly::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Jeton CSRF périmé (page restée ouverte longtemps) : message clair au lieu d'une page « 419 » brute.
        // (Laravel convertit TokenMismatchException en HttpException 419 avant d'appeler ces rendus.)
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }
            $msg = 'Votre page avait expiré : elle a été rechargée, veuillez recommencer. Les réponses déjà envoyées ne sont pas perdues.';
            if ($request->expectsJson()) {
                return response()->json(['message' => $msg, 'reload' => true], 419);
            }

            return redirect()->route($request->is('admin/*') ? 'admin.login' : 'home')->with('status', $msg);
        });
    })->create();

// Version portable : .env et storage/ dans « donnees », à côté du dossier « application » (voir App\Support\DataDir).
// La base suit dans config/database.php.
if ($data = App\Support\DataDir::resolve($app->basePath())) {
    $app->useEnvironmentPath($data);
    $app->useStoragePath($data.DIRECTORY_SEPARATOR.'storage');
}

return $app;