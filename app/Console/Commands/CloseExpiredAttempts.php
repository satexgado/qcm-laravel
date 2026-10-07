<?php

namespace App\Console\Commands;

use App\Models\Attempt;
use App\Services\AttemptService;
use Illuminate\Console\Command;

class CloseExpiredAttempts extends Command
{
    protected $signature = 'qcm:close-expired';

    protected $description = "Clôture automatiquement les tentatives dont l'échéance est dépassée (notées avec les réponses déjà données).";

    public function handle(AttemptService $service): int
    {
        $n = 0;
        // Échéance + délai de grâce dépassés (les réponses d'un téléphone qui se reconnecte restent acceptées pendant la grâce).
        $limit = now()->subSeconds(\App\Models\Setting::graceSeconds());
        Attempt::where('status', Attempt::OPEN)->where('deadline_at', '<=', $limit)->each(function (Attempt $a) use ($service, &$n) {
            $service->submit($a, 'auto');
            $n++;
        });
        $this->info("{$n} tentative(s) clôturée(s).");

        return self::SUCCESS;
    }
}
