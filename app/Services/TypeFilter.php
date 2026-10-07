<?php

namespace App\Services;

use App\Enums\TestType;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Filtre « type de test » de l'espace formateur (résultats, statistiques, export).
 * Par défaut : les évaluations seulement — les entraînements sont séparés.
 */
class TypeFilter
{
    public const EVALUATIONS = 'evaluations';
    public const ALL = 'tous';

    public static function normalize(?string $value): string
    {
        return in_array($value, self::keys(), true) ? $value : self::EVALUATIONS;
    }

    /** @return array<int, string> */
    public static function keys(): array
    {
        return [self::EVALUATIONS, self::ALL, ...TestType::values()];
    }

    /** @return array<string, string> clé => libellé */
    public static function options(): array
    {
        return [self::EVALUATIONS => 'Évaluations (normale + approfondie)', self::ALL => 'Tous les types']
            + collect(TestType::cases())->mapWithKeys(fn (TestType $t) => [$t->value => $t->label()])->all();
    }

    public static function apply(EloquentBuilder|Builder $query, string $filter, string $column = 'attempts.type'): void
    {
        match (true) {
            $filter === self::ALL => null,
            $filter === self::EVALUATIONS => $query->whereIn($column, array_map(fn (TestType $t) => $t->value, TestType::evaluations())),
            default => $query->where($column, $filter),
        };
    }

    /** Seuil de réussite unique si le filtre désigne un seul type, sinon null (types aux seuils différents). */
    public static function singleType(string $filter): ?TestType
    {
        return TestType::tryFrom($filter);
    }
}
