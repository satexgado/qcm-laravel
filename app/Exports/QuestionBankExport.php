<?php

namespace App\Exports;

use App\Models\Question;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithFreezePane;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Banque de questions au format Excel : une ligne par question, les propositions en colonnes.
 * Même format à l'export et à l'import (aller-retour sans perte). Toutes les cellules sont de type TEXTE :
 * un contenu qui commence par « = » n'est jamais interprété comme une formule, et « 1944 » reste « 1944 ».
 */
class QuestionBankExport implements Export, WithMultipleSheets
{
    public const OPTION_COLUMNS = 8;

    public const TYPE_LABELS = ['u' => 'Choix unique', 'm' => 'Choix multiples', 'v' => 'Vrai / Faux'];

    /** @param array<int>|null $ids  limite aux questions données (null = toute la banque) */
    public function __construct(private ?array $ids = null)
    {
    }

    /** @return array<int, string> */
    public static function headers(): array
    {
        $h = ['Code', 'Thème', 'Type', 'Question'];
        for ($i = 0; $i < self::OPTION_COLUMNS; $i++) {
            $h[] = 'Option '.chr(65 + $i);
        }

        return array_merge($h, ['Bonne(s) réponse(s)', 'Explication', 'Source', 'Active']);
    }

    /** @return array<int, string> */
    public static function row(Question $q): array
    {
        $opts = $q->options->sortBy('position')->values();
        $labels = [];
        for ($i = 0; $i < self::OPTION_COLUMNS; $i++) {
            $labels[] = $opts[$i]->label ?? '';
        }
        $correct = $q->type === 'v'
            ? ($opts->firstWhere('is_correct', true)->label ?? '')
            : $opts->filter(fn ($o) => $o->is_correct)->keys()->map(fn ($i) => chr(65 + $i))->implode(',');

        return array_merge([$q->code, $q->theme->name, self::TYPE_LABELS[$q->type] ?? $q->type, $q->text], $labels,
            [$correct, (string) $q->explanation, (string) $q->source, $q->is_active ? 'Oui' : 'Non']);
    }

    public function sheets(): array
    {
        $rows = [self::headers()];
        $query = Question::with(['theme', 'options'])->whereNull('archived_at')->orderBy('code');   // les archivées ne font pas partie de la banque exportée
        if ($this->ids !== null) {
            $query->whereIn('id', $this->ids);
        }
        foreach ($query->get() as $q) {
            $rows[] = self::row($q);
        }

        return [new QuestionSheet($rows), new ArraySheet("Mode d'emploi", array_map(fn ($l) => [$l], self::instructions()))];
    }

    /** @return array<int, string> */
    public static function instructions(): array
    {
        return [
            "MODE D'EMPLOI — banque de questions",
            '',
            "1. Une ligne = une question. Ne renommez pas les titres de colonnes de la feuille « Questions » ; l'ordre des colonnes n'a pas d'importance.",
            '2. Code : laissez vide pour créer une nouvelle question (un code est attribué). Un code existant met à jour la question correspondante. Les questions absentes du fichier ne sont jamais supprimées.',
            '3. Type : « Choix unique », « Choix multiples » ou « Vrai / Faux ».',
            '4. Option A à Option H : une proposition par colonne, sans trou (2 à 8 propositions). Pour « Vrai / Faux », laissez les options vides.',
            '5. Bonne(s) réponse(s) : les LETTRES des bonnes propositions, séparées par une virgule (ex. « B » ou « A,C,D »). Pour « Vrai / Faux » : « Vrai » ou « Faux ».',
            '6. Règles : choix unique = exactement 1 bonne réponse ; choix multiples = au moins 2 bonnes réponses et au moins 1 mauvaise ; propositions toutes différentes.',
            '7. Active : « Oui » ou « Non » (vide = inchangé, « Oui » pour une nouvelle question).',
            '8. Une question déjà posée à des candidats ne peut plus changer de type ni perdre de proposition (modifiez le texte ou ajoutez-en, ou désactivez-la et créez-en une nouvelle).',
            "9. Avant toute écriture, l'application affiche un aperçu (nouvelles, modifiées, erreurs) que vous pouvez corriger, puis vous confirmez.",
            '10. Enregistrez au format .xlsx (pas .xls ni .csv).',
        ];
    }
}

/** Feuille « Questions » : titres figés et en gras, colonnes dimensionnées, retour à la ligne, cellules texte. */
class QuestionSheet extends StringValueBinder implements Export, FromArray, WithColumnWidths, WithCustomValueBinder, WithFreezePane, WithStyles, WithTitle
{
    /** @param array<int, array<int, string>> $rows */
    public function __construct(private array $rows)
    {
    }

    public function array(): array
    {
        return $this->rows;
    }

    public function title(): string
    {
        return 'Questions';
    }

    public function freezePane(): string
    {
        return 'E2';
    }

    public function columnWidths(): array
    {
        $w = ['A' => 9, 'B' => 28, 'C' => 17, 'D' => 60];
        foreach (range('E', 'L') as $c) {
            $w[$c] = 34;
        }

        return $w + ['M' => 16, 'N' => 60, 'O' => 36, 'P' => 9];
    }

    public function styles(Worksheet $sheet): ?array
    {
        $sheet->getStyle('A1:P'.max(1, count($this->rows)))->getAlignment()->setWrapText(true)->setVertical('top');

        return [1 => ['font' => ['bold' => true], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'DCE5F5']]]];
    }
}
