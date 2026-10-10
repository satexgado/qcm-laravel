<?php

namespace App\Console\Commands;

use App\Models\Attempt;
use App\Services\AttemptService;
use App\Services\Scorer;
use Illuminate\Console\Command;

/**
 * Recalcule les tentatives terminées avec la règle actuelle (points partiels pour les choix multiples), à partir des réponses
 * enregistrées. Par défaut : simulation (rien n'est écrit). `--apply` écrit. Idempotent. Les tentatives en cours sont ignorées.
 */
class Rescore extends Command
{
    protected $signature = 'qcm:rescore {--apply : Écrire les nouveaux scores (sans cette option : simulation)}';

    protected $description = 'Recalcule les scores des tentatives terminées (points partiels des choix multiples). Simulation par défaut.';

    public function handle(AttemptService $service): int
    {
        $apply = (bool) $this->option('apply');
        $rows = [];
        $changed = 0;
        $flips = 0;

        foreach (Attempt::with('participant')->where('status', Attempt::DONE)->orderBy('id')->cursor() as $a) {
            $r = $service->rescore($a, $apply);
            if ($r['changed']) {
                $changed++;
            }
            if ($r['before']['admis'] !== $r['after']['admis']) {
                $flips++;
            }
            if ($r['changed'] || $this->output->isVerbose()) {
                $rows[] = [
                    $a->id, $a->holderName(), $a->typeLabel(),
                    Scorer::format($r['before']['score']).' / '.$a->total.' ('.$r['before']['pct'].' %)',
                    Scorer::format($r['after']['score']).' / '.$a->total.' ('.$r['after']['pct'].' %)',
                    $r['before']['admis'] === $r['after']['admis'] ? ($r['after']['admis'] ? 'Admis' : 'Non admis') : ($r['before']['admis'] ? 'Admis' : 'Non admis').' → '.($r['after']['admis'] ? 'Admis' : 'Non admis'),
                ];
            }
        }

        if ($rows) {
            $this->table(['#', 'Candidat', 'Test', 'Avant', 'Après', 'Statut'], $rows);
        }
        $this->info(($apply ? 'Recalcul appliqué' : 'SIMULATION (rien n\'est écrit ; relancez avec --apply)').' : '.$changed.' tentative(s) modifiée(s), dont '.$flips.' changement(s) de statut admis.');

        return self::SUCCESS;
    }
}
