<?php

return [
    // Sondages : participations acceptées depuis une même adresse réseau (frein au vote répété en navigation privée). 0 = sans limite.
    'survey_max_per_ip' => (int) env('QCM_SURVEY_MAX_PER_IP', 3),

    // Dossier des sauvegardes (null = storage/app/backups). Surchargé par les tests.
    'backup_dir' => env('QCM_BACKUP_DIR'),

    // Port du serveur (le lanceur le choisit : 80 si libre, sinon 8080…). Sert à l'adresse affichée en console.
    'port' => (int) env('QCM_PORT', 8080),

    // Réponses données AVANT l'échéance mais envoyées après (coupure Wi-Fi) : acceptées pendant ce délai (secondes).
    'grace_seconds' => 120,

    // Requêtes plus lentes que ce seuil (ms) : écrites dans storage/logs/laravel.log. 0 = désactivé.
    'slow_ms' => (int) env('QCM_SLOW_MS', 300),

    // Les 3 types de test proposés au candidat. Ce sont les valeurs par défaut :
    // le formateur peut les modifier dans Réglages (stockées en base, par type).
    'types' => [
        'entrainement' => ['questions' => 20, 'duration' => 20, 'threshold' => 60],
        'normale' => ['questions' => 30, 'duration' => 35, 'threshold' => 60],
        'approfondie' => ['questions' => 40, 'duration' => 45, 'threshold' => 60],
    ],
];
