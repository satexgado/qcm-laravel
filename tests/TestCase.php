<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Garde-fou : si la configuration est en cache (php artisan config:cache), Laravel ignore phpunit.xml et les tests
     * utiliseraient la VRAIE base de données (RefreshDatabase la viderait). On refuse donc de démarrer.
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        if ($app->configurationIsCached()) {
            throw new \RuntimeException("La configuration est en cache : lancez « php artisan config:clear » avant les tests (sinon ils s'exécuteraient sur la vraie base de données).");
        }

        return $app;
    }
}