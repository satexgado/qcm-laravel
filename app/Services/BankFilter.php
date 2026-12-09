<?php

namespace App\Services;

use App\Models\Question;
use Illuminate\Database\Eloquent\Builder;

/** Filtres de la banque de questions (recherche, thème, type, état) : une seule définition pour la liste, l'export et les actions en masse. */
class BankFilter
{
    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'], 'theme' => ['nullable', 'integer'],
            'type' => ['nullable', 'in:u,m,v'], 'state' => ['nullable', 'in:on,off'],
        ];
    }

    /** @param bool $archived  false = la banque (questions non archivées) ; true = la corbeille (questions archivées) */
    public static function query(array $f, bool $archived = false): Builder
    {
        $q = Question::query();
        $archived ? $q->whereNotNull('archived_at') : $q->whereNull('archived_at');
        if (! empty($f['theme'])) {
            $q->where('theme_id', $f['theme']);
        }
        if (! empty($f['type'])) {
            $q->where('type', $f['type']);
        }
        if (! empty($f['state']) && ! $archived) {
            $q->where('is_active', $f['state'] === 'on');
        }
        if (! empty($f['q'])) {
            $term = trim($f['q']);
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('text', 'like', $like));
        }

        return $q;
    }

    /** Les seuls champs de filtre d'une requête (pour les repasser d'une page à l'autre). @return array<string, string> */
    public static function only(array $input): array
    {
        return array_filter(array_intersect_key($input, array_flip(['q', 'theme', 'type', 'state'])), fn ($v) => $v !== null && $v !== '');
    }
}
