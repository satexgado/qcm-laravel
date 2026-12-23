<?php

namespace App\Console\Commands;

use App\Services\BackupException;
use App\Services\BackupService;
use Illuminate\Console\Command;

class Restore extends Command
{
    protected $signature = 'qcm:restore {file? : Nom de la sauvegarde (qcm-AAAA-MM-JJ_HH-MM-SS-….zip) ; sans nom : liste les sauvegardes} {--yes : Ne pas demander confirmation} {--password= : Mot de passe d\'une sauvegarde chiffrée sur un autre poste}';

    protected $description = "Restaure une sauvegarde (à chaud, tout ou rien). L'état actuel est sauvegardé juste avant.";

    public function handle(BackupService $backups): int
    {
        $file = $this->argument('file');
        if (! $file) {
            foreach ($backups->list() as $b) {
                $this->line(sprintf('%s   %s   %d Ko   %s', $b['name'], date('d/m/Y H:i', $b['at']), $b['bytes'] / 1024, $b['reason']));
            }

            return self::SUCCESS;
        }
        if (! $this->option('yes') && ! $this->confirm("Remplacer TOUTES les données actuelles par celles de {$file} ? (l'état actuel est sauvegardé avant)")) {
            return self::FAILURE;
        }
        try {
            $r = $backups->restore($file, $this->option('password'));
        } catch (BackupException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Restauration terminée. Sauvegarde de sécurité de l'état précédent : {$r['safety']}");

        return self::SUCCESS;
    }
}