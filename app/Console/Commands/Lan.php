<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Services\NetworkInfo;
use Illuminate\Console\Command;

class Lan extends Command
{
    protected $signature = 'qcm:lan
        {--port= : Port du serveur (sinon QCM_PORT / 8080)}
        {--announce : Note cette adresse comme « annoncée » aux participants (sert à détecter un changement ensuite)}
        {--refresh : Relit les noms des cartes réseau avec PowerShell (≈ 6 s) avant de classer}
        {--json : Sortie JSON (adresse, port, Wi-Fi, matrice du QR) pour le script de lancement}';

    protected $description = "Affiche l'adresse du serveur sur le réseau local, avec un QR code (aucun internet nécessaire).";

    public function handle(NetworkInfo $net): int
    {
        if ($this->option('refresh')) {
            NetworkInfo::refreshNamesNow();
        }
        $port = (int) ($this->option('port') ?: config('qcm.port'));
        $sel = $net->selected();

        if (! $sel) {
            $this->option('json') ? $this->line(json_encode(['address' => null])) : $this->error("Aucun réseau détecté : connectez le PC au Wi-Fi ou au câble de la salle.");

            return self::FAILURE;
        }
        $url = NetworkInfo::url($sel['address'], $port);
        if ($this->option('announce')) {
            Setting::set('room.announced', $sel['address']);
        }

        if ($this->option('json')) {
            $this->line(json_encode([
                'address' => $sel['address'], 'port' => $port, 'url' => $url, 'wifi' => $net->wifiName(), 'label' => $sel['label'],
                'candidates' => array_map(fn ($c) => ['address' => $c['address'], 'label' => $c['label']], $net->candidates()),
                'matrix' => NetworkInfo::qrMatrix($url),
            ], JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line("  <options=bold>Adresse du QCM pour les participants :</>");
        $this->line("  <fg=cyan;options=bold>{$url}</>");
        if ($w = $net->wifiName()) {
            $this->line("  Réseau Wi-Fi : <options=bold>{$w}</>");
        }
        $this->line("  Interface : {$sel['label']}");
        if (count($c = $net->candidates()) > 1) {
            $this->line('  Autres adresses possibles : '.implode(', ', array_map(fn ($x) => $x['address'].' ('.$x['label'].')', array_slice($c, 1))));
        }
        $this->newLine();
        foreach ($this->consoleQr(NetworkInfo::qrMatrix($url)) as $line) {
            $this->line('  '.$line);
        }
        $this->newLine();

        return self::SUCCESS;
    }

    /** QR en couleurs de fond (2 caractères par module) avec marge claire ; repli en caractères pleins sans couleur. @return array<int, string> */
    private function consoleQr(array $m): array
    {
        $n = count($m);
        $colored = $this->output->isDecorated();
        $cell = fn (bool $dark) => $colored ? ($dark ? '<bg=black>  </>' : '<bg=white>  </>') : ($dark ? '██' : '  ');
        $lines = [];
        for ($y = -2; $y < $n + 2; $y++) {
            $row = '';
            for ($x = -2; $x < $n + 2; $x++) {
                $dark = $y >= 0 && $y < $n && $x >= 0 && $x < $n && $m[$y][$x] === 1;
                $row .= $cell($dark);
            }
            $lines[] = $row;
        }

        return $lines;
    }
}