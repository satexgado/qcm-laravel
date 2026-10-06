<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class MakeAdmin extends Command
{
    protected $signature = 'qcm:make-admin {email} {--name=Formateur} {--password= : Mot de passe (sinon demandé en saisie masquée)}';

    protected $description = 'Crée ou met à jour un compte formateur.';

    public function handle(): int
    {
        $password = $this->option('password') ?: $this->secret('Mot de passe (12 caractères minimum)');
        if (! $password || mb_strlen($password) < 12) {
            $this->error('Mot de passe trop court (12 caractères minimum).');

            return self::FAILURE;
        }

        $user = User::updateOrCreate(['email' => $this->argument('email')], ['name' => $this->option('name'), 'password' => Hash::make($password)]);
        $this->info("Compte formateur prêt : {$user->email}");

        return self::SUCCESS;
    }
}
