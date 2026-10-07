<?php

namespace App\Console\Commands;

use App\Services\BackupException;
use App\Services\BackupService;
use Illuminate\Console\Command;

class Backup extends Command
{
    protected $signature = 'qcm:backup {--reason=manuelle : manuelle, auto, demarrage, arret…}';

    protected $description = 'Sauvegarde la base de données (instantané cohérent, même pendant une session) dans un fichier .zip.';

    public function handle(BackupService $backups): int
    {
        try {
            $info = $backups->create((string) $this->option('reason'));
        } catch (BackupException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($info === null) {
            $this->line('Aucun changement depuis la dernière sauvegarde : rien à faire.');

            return self::SUCCESS;
        }
        $this->info("Sauvegarde créée : {$info['name']} (".round($info['bytes'] / 1024).' Ko, '.$info['counts']['attempts'].' tentative(s), '.$info['counts']['attempt_answers'].' réponse(s)).');

        return self::SUCCESS;
    }
}