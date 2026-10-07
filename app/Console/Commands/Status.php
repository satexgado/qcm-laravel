<?php

namespace App\Console\Commands;

use App\Models\Question;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** État de l'installation, lu par le script de lancement (base prête ? banque importée ? compte formateur ? PHP assez récent ?). */
class Status extends Command
{
    protected $signature = 'qcm:status {--json : Sortie JSON}';

    protected $description = "Résumé de l'installation (base, banque de questions, compte formateur, version de PHP).";

    public function handle(): int
    {
        $ready = Schema::hasTable('migrations') && Schema::hasTable('questions') && Schema::hasTable('users');
        $s = [
            'php' => PHP_VERSION,
            'php_ok' => PHP_VERSION_ID >= 80400,   // transaction_mode=IMMEDIATE n'est appliqué par Laravel que depuis PHP 8.4
            'sqlite' => (string) DB::selectOne('select sqlite_version() v')->v,
            'tables_ready' => $ready,
            'questions' => $ready ? Question::count() : 0,
            'admins' => $ready ? User::count() : 0,
            'journal_mode' => (string) (DB::selectOne('pragma journal_mode')->journal_mode ?? ''),
        ];
        if ($this->option('json')) {
            $this->line(json_encode($s));

            return self::SUCCESS;
        }
        foreach ($s as $k => $v) {
            $this->line(str_pad($k, 14).' : '.(is_bool($v) ? ($v ? 'oui' : 'non') : $v));
        }

        return self::SUCCESS;
    }
}