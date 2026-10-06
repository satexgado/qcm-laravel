<?php

use Illuminate\Support\Facades\Schedule;

// Clôture les tentatives abandonnées une fois l'échéance passée (cron : * * * * * php artisan schedule:run).
Schedule::command('qcm:close-expired')->everyMinute()->withoutOverlapping();
