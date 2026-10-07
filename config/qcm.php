<?php

return [
    // Nombre de questions tirées par tentative.
    'questions_per_attempt' => 30,

    // Durée par défaut (minutes) d'une tentative.
    'default_duration_min' => 35,

    // Code d'accès initial (utilisé par le seeder si aucun code n'est encore enregistré en base).
    'initial_access_code' => env('QCM_ACCESS_CODE'),
];
