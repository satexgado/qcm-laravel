<?php

use Illuminate\Support\Facades\Schedule;

// Clôture les tentatives abandonnées une fois l'échéance passée (cron : * * * * * php artisan schedule:run).
Schedule::command('qcm:close-expired')->everyMinute()->withoutOverlapping();

// Sauvegarde automatique toutes les 10 minutes (ignorée si rien n'a changé). Nécessite « php artisan schedule:work » (lancé par le script de lancement).
// Purge des fichiers de session périmés (le ramasse-miettes aléatoire de Laravel est désactivé : il parcourt tout le dossier en pleine session).
Schedule::call(function () {
    $limit = time() - (int) config('session.lifetime') * 60;
    foreach (glob(storage_path('framework/sessions/*')) ?: [] as $f) {
        if (is_file($f) && filemtime($f) < $limit) {
            @unlink($f);
        }
    }
})->name('qcm-purge-sessions')->hourly();

// Entretien SQLite : statistiques du planificateur de requêtes + recyclage du journal WAL (sans bloquer les écritures).
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::statement('PRAGMA optimize');
    \Illuminate\Support\Facades\DB::select('PRAGMA wal_checkpoint(PASSIVE)');
})->name('qcm-sqlite-maintenance')->everyThirtyMinutes();

Schedule::command('qcm:backup --reason=auto')->everyTenMinutes()->withoutOverlapping();
