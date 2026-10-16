<?php

namespace App\Enums;

use App\Models\Setting;

/** Type de test choisi par le candidat. Les paramètres (questions / durée / seuil) sont réglables par type. */
enum TestType: string
{
    case Entrainement = 'entrainement';
    case Normale = 'normale';
    case Approfondie = 'approfondie';

    public function label(): string
    {
        return match ($this) {
            self::Entrainement => 'Entraînement rapide',
            self::Normale => 'Évaluation normale',
            self::Approfondie => 'Évaluation approfondie',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Entrainement => 'Pour réviser avant le vrai test. Refaisable autant de fois que vous voulez.',
            self::Normale => "Évaluation standard, par exemple pour les candidats à un poste. Passée avec le code personnel remis par le formateur.",
            self::Approfondie => "Évaluation plus complète, par exemple pour les candidats à un poste. Passée avec le code personnel remis par le formateur.",
        };
    }

    public function isTraining(): bool
    {
        return $this === self::Entrainement;
    }

    public function questions(): int
    {
        return max(1, $this->param('questions'));
    }

    public function durationMin(): int
    {
        return max(1, $this->param('duration'));
    }

    public function threshold(): int
    {
        return min(100, max(0, $this->param('threshold')));
    }

    /** Ce que le candidat voit APRÈS le test : « score » (note seulement), « themes » (note + thèmes), « full » (correction complète). */
    public const REVIEW_LABELS = ['score' => 'Score seulement', 'themes' => 'Score et résultats par thème', 'full' => 'Correction complète (questions, bonnes réponses, explications)'];

    public function review(): string
    {
        $v = (string) Setting::get($this->settingKey('review'), 'full');

        return array_key_exists($v, self::REVIEW_LABELS) ? $v : 'full';
    }

    /** Clé de réglage en base, ex. « type.normale.questions ». */
    public function settingKey(string $param): string
    {
        return "type.{$this->value}.{$param}";
    }

    private function param(string $name): int
    {
        return (int) Setting::get($this->settingKey($name), config("qcm.types.{$this->value}.{$name}"));
    }

    /** @return array<int, self> */
    public static function evaluations(): array
    {
        return [self::Normale, self::Approfondie];
    }

    /** Plus grand nombre de questions demandé parmi les types. */
    public static function maxQuestions(): int
    {
        return max(array_map(fn (self $t) => $t->questions(), self::cases()));
    }

    /** Valeurs acceptées par les formulaires. */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
