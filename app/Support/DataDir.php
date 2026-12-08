<?php

namespace App\Support;

/**
 * Dossier des DONNÉES de la version portable.
 *
 *   QCM/
 *   ├── runtime/       Apache + PHP fournis
 *   ├── application/   le code (remplacé à chaque mise à jour)  ← base_path()
 *   └── donnees/       .env, database.sqlite, storage/ (jamais écrasés)
 *
 * Retourne le chemin de « donnees » si l'application tourne dans cette structure, ou si QCM_DATA_DIR l'indique ; sinon null
 * (installation classique : tout reste dans le dossier du projet, comme avant).
 */
class DataDir
{
    public static function resolve(string $basePath, ?string $override = null): ?string
    {
        $override ??= ($v = getenv('QCM_DATA_DIR')) !== false ? $v : null;
        if ($override !== null && $override !== '') {
            return rtrim($override, '\\/');
        }
        $candidate = dirname($basePath).DIRECTORY_SEPARATOR.'donnees';

        return strtolower(basename($basePath)) === 'application' && is_dir($candidate) ? $candidate : null;
    }

    /** Chemin de la base SQLite : dans « donnees » en version portable, sinon database/database.sqlite. */
    public static function database(string $basePath): string
    {
        $dir = self::resolve($basePath);

        return $dir !== null ? $dir.DIRECTORY_SEPARATOR.'database.sqlite' : $basePath.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'database.sqlite';
    }
}
