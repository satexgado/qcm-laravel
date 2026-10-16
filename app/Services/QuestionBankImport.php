<?php

namespace App\Services;

use App\Exports\QuestionBankExport;
use App\Models\Question;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

/** Lecture d'un fichier Excel de banque de questions (voir QuestionBankExport pour le format) et évaluation ligne par ligne. */
class QuestionBankImport
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 2000;

    private QuestionBank $bank;

    public function __construct(?QuestionBank $bank = null)
    {
        $this->bank = $bank ?? new QuestionBank();
    }

    /** « Bonne(s) réponse(s) » devient « bonnesreponses » : minuscules, sans accents ni ponctuation. */
    private static function norm(?string $s): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii((string) $s)));
    }

    /** Valeur de cellule en texte (entiers sans « .0 », booléens Excel « VRAI/FAUX » en Vrai/Faux). */
    private static function text(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'Vrai' : 'Faux';
        }
        if (is_float($v) && floor($v) === $v && abs($v) < 1e15) {
            return (string) (int) $v;
        }

        return trim(str_replace(["\r\n", "\r"], "\n", (string) $v));
    }

    private static function type(string $v): ?string
    {
        return match (self::norm($v)) {
            'u', 'unique', 'choixunique', 'choixsimple' => 'u',
            'm', 'multiple', 'multiples', 'choixmultiple', 'choixmultiples' => 'm',
            'v', 'vf', 'vraifaux', 'vraioufaux' => 'v',
            default => null,
        };
    }

    /**
     * Lit le fichier.
     *
     * @return array{error: ?string, rows: array<int, array<string, mixed>>}  lignes : n (n° de ligne Excel), data, parse_errors
     */
    public function parse(string $path): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            return ['error' => 'Fichier introuvable ou trop volumineux (5 Mo maximum).', 'rows' => []];
        }

        try {
            $reader = IOFactory::createReader('Xlsx');   // .xlsx uniquement
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
            $sheet = $book->getSheetByName('Questions') ?? $book->getSheet(0);
            $grid = $sheet->toArray(null, false, false, false);   // aucune formule n'est calculée
        } catch (\Throwable $e) {
            return ['error' => "Impossible de lire ce fichier : ce n'est pas un classeur Excel .xlsx valide.", 'rows' => []];
        }

        // Ligne de titres = première ligne non vide.
        $headerAt = null;
        foreach ($grid as $i => $r) {
            if (array_filter($r, fn ($c) => self::text($c) !== '')) {
                $headerAt = $i;
                break;
            }
        }
        if ($headerAt === null) {
            return ['error' => 'Le fichier est vide.', 'rows' => []];
        }

        $col = [];
        foreach ($grid[$headerAt] as $i => $h) {
            $col[self::norm(self::text($h))] ??= $i;
        }
        $alias = ['enonce' => 'question', 'actif' => 'active', 'bonnereponse' => 'bonnesreponses', 'bonnesreponse' => 'bonnesreponses', 'bonnereponses' => 'bonnesreponses', 'reponses' => 'bonnesreponses'];
        foreach ($alias as $from => $to) {
            if (isset($col[$from]) && ! isset($col[$to])) {
                $col[$to] = $col[$from];
            }
        }
        $missing = [];
        foreach (['theme' => 'Thème', 'type' => 'Type', 'question' => 'Question', 'optiona' => 'Option A', 'optionb' => 'Option B', 'bonnesreponses' => 'Bonne(s) réponse(s)'] as $k => $label) {
            if (! isset($col[$k])) {
                $missing[] = $label;
            }
        }
        if ($missing) {
            return ['error' => 'Colonne(s) manquante(s) : '.implode(', ', $missing).". Gardez les titres de la feuille « Questions » (voir « Mode d'emploi »).", 'rows' => []];
        }

        $get = fn (array $r, string $k): string => isset($col[$k]) ? self::text($r[$col[$k]] ?? null) : '';
        $rows = [];
        foreach ($grid as $i => $r) {
            if ($i <= $headerAt || ! array_filter($r, fn ($c) => self::text($c) !== '')) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                return ['error' => 'Plus de '.self::MAX_ROWS.' lignes : découpez le fichier.', 'rows' => []];
            }
            $rows[] = $this->readRow($i + 1, $r, $get);
        }

        return ['error' => $rows ? null : 'Aucune question dans le fichier.', 'rows' => $rows];
    }

    private function readRow(int $n, array $r, \Closure $get): array
    {
        $errors = [];
        $type = self::type($get($r, 'type'));
        if ($type === null) {
            $errors[] = 'Type illisible : « '.$get($r, 'type').' » (attendu : Choix unique, Choix multiples ou Vrai / Faux).';
        }

        // Propositions A..H : on retire les cases vides de fin ; un trou au milieu est une erreur.
        $labels = [];
        for ($i = 0; $i < QuestionBankExport::OPTION_COLUMNS; $i++) {
            $labels[] = $get($r, 'option'.chr(97 + $i));
        }
        while ($labels && end($labels) === '') {
            array_pop($labels);
        }
        if ($type !== 'v' && in_array('', $labels, true)) {
            $errors[] = 'Une proposition est vide entre deux propositions remplies (pas de trou entre les colonnes Option).';
        }

        $answer = $get($r, 'bonnesreponses');
        $correct = [];
        if ($type === 'v') {
            $labels = ['Vrai', 'Faux'];
            $k = self::norm($answer);
            if (in_array($k, ['vrai', 'v', 'a', 'true'], true)) {
                $correct = [0];
            } elseif (in_array($k, ['faux', 'f', 'b', 'false'], true)) {
                $correct = [1];
            } else {
                $errors[] = 'Vrai / Faux : la bonne réponse doit être « Vrai » ou « Faux » (lu : « '.$answer.' »).';
            }
        } elseif ($type !== null) {
            if ($answer === '' || ! preg_match('/^[\sA-Ha-h,;\/+&-]+$/u', $answer)) {
                $errors[] = 'Bonne(s) réponse(s) illisible(s) : « '.$answer.' » (attendu : des lettres A à H, ex. « B » ou « A,C »).';
            } else {
                preg_match_all('/[A-H]/', strtoupper($answer), $m);
                foreach (array_unique($m[0]) as $letter) {
                    $idx = ord($letter) - 65;
                    if ($idx >= count($labels)) {
                        $errors[] = "La bonne réponse $letter ne correspond à aucune proposition.";
                    } else {
                        $correct[] = $idx;
                    }
                }
            }
        }

        $raw = $get($r, 'active');
        $act = self::norm($raw);
        $active = null;
        if ($act !== '') {
            if (in_array($act, ['oui', 'o', 'yes', 'y', '1', 'x', 'vrai', 'true', 'actif', 'active'], true)) {
                $active = true;
            } elseif (in_array($act, ['non', 'n', 'no', '0', 'faux', 'false', 'inactif', 'desactivee', 'desactive'], true)) {
                $active = false;
            } else {
                $errors[] = 'Colonne Active illisible : « '.$raw.' » (attendu : Oui ou Non).';
            }
        }

        $data = QuestionBank::normalize([
            'code' => strtoupper($get($r, 'code')), 'theme' => $get($r, 'theme'), 'type' => (string) $type, 'text' => $get($r, 'question'),
            'explanation' => $get($r, 'explication'), 'source' => $get($r, 'source'), 'active' => $active,
            'options' => array_map(fn ($l, $i) => ['label' => $l, 'correct' => in_array($i, $correct, true)], $labels, array_keys($labels)),
        ]);

        return ['n' => $n, 'data' => $data, 'parse_errors' => $errors];
    }

    /**
     * Statut d'une ligne : new | changed | unchanged | error | refused (avec messages et champs modifiés).
     *
     * @param  array<string, mixed>  $row  ligne stockée : data, parse_errors
     * @return array{status: string, messages: array<int, string>, changes: array<int, string>, question_id: ?int}
     */
    public function evaluate(array $row, bool $allowNewThemes): array
    {
        $d = $row['data'];
        $existing = $d['code'] ? Question::with(['theme', 'options'])->where('code', $d['code'])->first() : null;
        $errors = array_merge($row['parse_errors'] ?? [], $this->bank->validate($d, $existing, $allowNewThemes));

        if ($errors) {
            $refused = collect($errors)->contains(fn ($m) => str_contains($m, 'déjà été posée') || str_contains($m, 'test(s) en cours'));

            return ['status' => $refused ? 'refused' : 'error', 'messages' => array_values(array_unique($errors)), 'changes' => [], 'question_id' => $existing?->id];
        }
        if (! $existing) {
            return ['status' => 'new', 'messages' => [], 'changes' => [], 'question_id' => null];
        }
        $changes = $this->bank->diff($d, $existing);

        return ['status' => $changes ? 'changed' : 'unchanged', 'messages' => [], 'changes' => $changes, 'question_id' => $existing->id];
    }
}
