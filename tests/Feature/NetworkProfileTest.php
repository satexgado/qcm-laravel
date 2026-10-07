<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Profil « réseau local » : garde-fous sur la configuration qui évite « database is locked » à 100 participants
 * (constatés par mesure : voir docs/charge-phase1.md).
 */
class NetworkProfileTest extends TestCase
{
    private function example(): array
    {
        $env = [];
        foreach (file(dirname(__DIR__, 2).'/.env.example', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line[0] !== '#' && str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $env[$k] = trim($v, "\"' ");
            }
        }

        return $env;
    }

    public function test_env_example_is_the_lan_profile(): void
    {
        $env = $this->example();
        $expected = [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'LOG_LEVEL' => 'warning',
            'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
            'SESSION_DOMAIN' => 'null', 'SESSION_SECURE_COOKIE' => 'false', 'DB_CONNECTION' => 'sqlite',
        ];
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $env[$key] ?? null, "{$key} doit valoir {$value} dans .env.example");
        }
        $this->assertGreaterThanOrEqual(480, (int) $env['SESSION_LIFETIME'], 'Session trop courte pour une longue pause en salle.');
    }

    public function test_sqlite_is_configured_for_concurrent_writers(): void
    {
        $db = require dirname(__DIR__, 2).'/config/database.php';
        $sqlite = $db['connections']['sqlite'];

        $this->assertSame('WAL', $sqlite['journal_mode']);
        $this->assertGreaterThanOrEqual(10000, $sqlite['busy_timeout']);
        $this->assertSame('IMMEDIATE', strtoupper(env('DB_TRANSACTION_MODE', $sqlite['transaction_mode'])));
        $this->assertTrue($sqlite['foreign_key_constraints']);
    }

    public function test_php_is_recent_enough_for_immediate_transactions(): void
    {
        // Laravel 12 ignore 'transaction_mode' sous PHP < 8.4 : les transactions restent DEFERRED et les écritures simultanées
        // échouent aussitôt avec « database is locked » (sans attendre busy_timeout). Le serveur de salle doit donc tourner en PHP >= 8.4.
        $this->assertGreaterThanOrEqual(80400, PHP_VERSION_ID, 'PHP < 8.4 : transaction_mode=IMMEDIATE est ignoré par Laravel (écritures simultanées fragiles).');
    }
}
