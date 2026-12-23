<?php

namespace App\Services;

use App\Models\Survey;

/**
 * Canal temps réel d'une session en direct. Aujourd'hui : interrogation courte (PollingChannel). Cette interface permet de passer plus tard
 * à Laravel Reverb sans toucher aux contrôleurs : seul le transport change, pas le contenu de l'état.
 */
interface LiveChannel
{
    /** État public du sondage (sans rien de propre à un participant), avec sa version : @return array{rev:int, version:string, at:float, data:array<string, mixed>, count:int} */
    public function snapshot(Survey $s): array;

    /** À appeler après CHAQUE action de l'animateur : fait avancer la version et invalide l'état en cache. */
    public function hostChanged(Survey $s): void;

    /** Secondes avant le prochain relevé conseillé à un téléphone, selon l'effectif et l'état de la session. */
    public function pollSeconds(Survey $s, int $participants): int;
}
