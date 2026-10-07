<?php

use Illuminate\Support\Facades\Schedule;

// Clôture les tentatives abandonnées une fois l'échéance passée (cron : * * * * * php artisan schedule:run).
Schedule::command('qcm:close-expired')->everyMinute()->withoutOverlapping();

// Sauvegarde automatique toutes les 10 minutes (ignorée si rien n'a changé). Nécessite « php artisan schedule:work » (lancé par le script de lancement).
Schedule::command('qcm:backup --reason=auto')->everyTenMinutes()->withoutOverlapping();
