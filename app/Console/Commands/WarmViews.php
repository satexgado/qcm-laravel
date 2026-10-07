<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Précompile toutes les vues Blade avec les MÊMES chemins que ceux utilisés à l'exécution.
 *
 * `view:cache` ne suffit pas sous Windows : il compile avec des chemins en « \ » alors que le moteur de vues cherche en « / »,
 * donc les fichiers compilés ne sont jamais réutilisés et chaque vue est compilée à la première requête. Quand 100 requêtes
 * arrivent en même temps, plusieurs threads compilent la même vue et l'un d'eux échoue (« rename … Accès refusé »).
 */
class WarmViews extends Command
{
    protected $signature = 'qcm:warm-views';

    protected $description = 'Précompile les vues Blade (évite la compilation simultanée au premier affichage)';

    public function handle(): int
    {
        $finder = app('view.finder');
        $compiler = app('view.engine.resolver')->resolve('blade')->getCompiler();
        $root = resource_path('views');
        $n = 0;
        foreach (File::allFiles($root) as $file) {
            if (! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $name = str_replace([DIRECTORY_SEPARATOR, '/'], '.', substr($file->getRelativePathname(), 0, -strlen('.blade.php')));
            $compiler->compile($finder->find($name));
            $n++;
        }
        $this->info("{$n} vue(s) précompilée(s).");

        return self::SUCCESS;
    }
}
