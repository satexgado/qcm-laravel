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
        Attempt::where('status', Attempt::OPEN)->where('deadline_at', '<=', now())->each(function (Attempt $a) use ($service, &$n) {
            $service->submit($a, 'auto');
            $n++;
        });
        $this->info("{$n} tentative(s) clôturée(s).");

        return self::SUCCESS;
    }
}
