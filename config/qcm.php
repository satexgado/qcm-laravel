<?php

return [
    // Les 3 types de test proposés au candidat. Ce sont les valeurs par défaut :
    // le formateur peut les modifier dans Réglages (stockées en base, par type).
    'types' => [
        'entrainement' => ['questions' => 20, 'duration' => 20, 'threshold' => 60],
        'normale' => ['questions' => 30, 'duration' => 35, 'threshold' => 60],
        'approfondie' => ['questions' => 40, 'duration' => 45, 'threshold' => 60],
    ],

    // Code d'accès initial (utilisé par le seeder si aucun code n'est encore enregistré en base).
    'initial_access_code' => env('QCM_ACCESS_CODE'),
];
