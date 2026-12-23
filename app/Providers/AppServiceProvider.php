<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Sessions en direct : transport actuel = interrogation courte ; remplaçable (Reverb) sans toucher aux contrôleurs.
        $this->app->bind(\App\Services\LiveChannel::class, \App\Services\PollingChannel::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
