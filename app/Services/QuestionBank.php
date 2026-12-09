<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Theme;
use Illuminate\Support\Facades\DB;

/**
 * Règles et écriture de la banque de questions, communes au formulaire d'édition ET à l'import Excel
 * (une seule source de vérité : les deux ne peuvent pas diverger).
 *
 * Format d'une question (« data ») :
 *   code ?string · theme string (nom) · type u|m|v · text string · explanation string · source string
 *   options list<array{label:string, correct:bool}> · active ?bool (null = inchangé / actif pour une nouvelle)
 */
class QuestionBank
{
    public const MAX_OPTIONS = 8;
    public const DEFAULT_SOURCE = 'Ajoutée par le formateur';

    /** Texte « canonique » d'un libellé pour détecter les doublons (casse, espaces). */
    public static function key(string $label): string
    {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($label)));
    }

    /** Nettoie une saisie brute (espaces, retours de ligne) sans en changer le sens. */
    public static function normalize(array $d): array
    {
        $opts = [];
        foreach (array_values($d['options'] ?? []) as $o) {
            $opts[] = ['label' => trim(preg_replace('/[ \t]+/u', ' ', (string) ($o['label'] ?? ''))), 'correct' => (bool) ($o['correct'] ?? false)];
        }
        $type = (string) ($d['type'] ?? '');
        if ($type === 'v') {   // Vrai/Faux : libellés imposés ; la 1re proposition est « Vrai », la 2e « Faux »
            $opts = [['label' => 'Vrai', 'correct' => (bool) ($opts[0]['correct'] ?? false)], ['label' => 'Faux', 'correct' => (bool) ($opts[1]['correct'] ?? false)]];
        }

        return [
            'code' => isset($d['code']) && trim((string) $d['code']) !== '' ? trim((string) $d['code']) : null,
            'theme' => trim(preg_replace('/\s+/u', ' ', (string) ($d['theme'] ?? ''))),
            'type' => $type,
            'text' => trim((string) ($d['text'] ?? '')),
            'explanation' => trim((string) ($d['explanation'] ?? '')),
            'source' => trim((string) ($d['source'] ?? '')),
            'options' => $opts,
            'active' => array_key_exists('active', $d) ? ($d['active'] === null ? null : (bool) $d['active']) : null,
        ];
    }

    /** Nombre de fois où la question a été posée, et nombre de tests EN COURS qui la contiennent. @return array{asked:int, open:int} */
    public function usage(?Question $q): array
    {
        if (! $q) {
            return ['asked' => 0, 'open' => 0];
        }
        $asked = DB::table('attempt_questions')->where('question_id', $q->id)->count();
        $open = $asked ? DB::table('attempt_questions as aq')->join('attempts as a', 'a.id', '=', 'aq.attempt_id')
            ->where('aq.question_id', $q->id)->where('a.status', 'en_cours')->count() : 0;

        return compact('asked', 'open');
    }

    /**
     * Valide une question normalisée. Retourne la liste des messages d'erreur (vide = valide).
     *
     * @param  bool  $allowNewTheme  false : un thème inconnu est une erreur (garde-fou contre les fautes de frappe)
     * @return array<int, string>
     */
    public function validate(array $d, ?Question $existing = null, bool $allowNewTheme = true): array
    {
        $e = [];
        if (! in_array($d['type'], ['u', 'm', 'v'], true)) {
            $e[] = 'Type inconnu : choisissez « Choix unique », « Choix multiples » ou « Vrai / Faux ».';
        }
        if ($d['text'] === '') {
            $e[] = "L'énoncé de la question est vide.";
        } elseif (mb_strlen($d['text']) > 1000) {
            $e[] = "L'énoncé dépasse 1000 caractères.";
        }
        if ($d['theme'] === '') {
            $e[] = 'Le thème est obligatoire.';
        } elseif (mb_strlen($d['theme']) > 120) {
            $e[] = 'Le nom du thème dépasse 120 caractères.';
        } elseif (! $allowNewTheme && ! $this->findTheme($d['theme'])) {
            $e[] = "Thème inconnu « {$d['theme']} » (cochez « Créer les nouveaux thèmes » si c'est voulu).";
        }
        if (mb_strlen($d['explanation']) > 2000) {
            $e[] = "L'explication dépasse 2000 caractères.";
        }
        if (mb_strlen($d['source']) > 500) {
            $e[] = 'La source dépasse 500 caractères.';
        }
        if ($d['code'] !== null) {
            if (! preg_match('/^[A-Za-z0-9_-]{1,10}$/', $d['code'])) {
                $e[] = 'Le code doit faire 10 caractères au plus (lettres, chiffres, - et _).';
            } elseif (Question::where('code', $d['code'])->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists()) {
                $e[] = "Le code {$d['code']} est déjà utilisé par une autre question.";
            }
        }

        $opts = $d['options'];
        $n = count($opts);
        if ($d['type'] === 'v') {
            if (count(array_filter($opts, fn ($o) => $o['correct'])) !== 1) {
                $e[] = 'Vrai / Faux : indiquez si la bonne réponse est « Vrai » ou « Faux ».';
            }
        } else {
            if ($n < 2) {
                $e[] = 'Il faut au moins 2 propositions.';
            }
            if ($n > self::MAX_OPTIONS) {
                $e[] = 'Il y a plus de '.self::MAX_OPTIONS.' propositions (maximum '.self::MAX_OPTIONS.').';
            }
            $seen = [];
            foreach ($opts as $i => $o) {
                $l = chr(65 + $i);
                if ($o['label'] === '') {
                    $e[] = "La proposition $l est vide.";
                } elseif (mb_strlen($o['label']) > 500) {
                    $e[] = "La proposition $l dépasse 500 caractères.";
                } elseif (isset($seen[self::key($o['label'])])) {
                    $e[] = "Les propositions {$seen[self::key($o['label'])]} et $l sont identiques.";
                } else {
                    $seen[self::key($o['label'])] = $l;
                }
            }
            $good = count(array_filter($opts, fn ($o) => $o['correct']));
            if ($d['type'] === 'u' && $good !== 1) {
                $e[] = 'Choix unique : exactement 1 bonne réponse est attendue ('.$good.' indiquée(s)).';
            }
            if ($d['type'] === 'm' && ($good < 2 || $good >= $n)) {
                $e[] = 'Choix multiples : au moins 2 bonnes réponses et au moins 1 mauvaise sont attendues.';
            }
        }

        // Questions déjà posées : on protège l'historique des candidats et les tests en cours.
        if ($existing && $e === []) {
            $u = $this->usage($existing);
            $before = $existing->options->sortBy('position')->values();
            if ($u['asked'] > 0) {
                if ($d['type'] !== $existing->type) {
                    $e[] = "Cette question a déjà été posée {$u['asked']} fois : on ne peut plus changer son type. Désactivez-la et créez-en une nouvelle.";
                }
                if (count($opts) < $before->count()) {
                    $e[] = "Cette question a déjà été posée : on ne peut plus supprimer de proposition (vous pouvez en modifier le texte ou en ajouter). Désactivez-la et créez-en une nouvelle si besoin.";
                }
            }
            if ($u['open'] > 0) {
                $sameCorrect = $before->count() === count($opts) && $before->every(fn ($o, $i) => (bool) $o->is_correct === $opts[$i]['correct']);
                if (! $sameCorrect) {
                    $e[] = "{$u['open']} test(s) en cours contiennent cette question : on ne peut pas changer ses bonnes réponses ni son nombre de propositions avant la fin de ces tests.";
                }
            }
        }

        return $e;
    }

    /** Champs qui diffèrent entre une question normalisée et la question en base. @return array<int, string> */
    public function diff(array $d, Question $q): array
    {
        $changed = [];
        if (mb_strtolower($d['theme']) !== mb_strtolower($q->theme->name)) {
            $changed[] = 'thème';
        }
        if ($d['type'] !== $q->type) {
            $changed[] = 'type';
        }
        if ($d['text'] !== $q->text) {
            $changed[] = 'énoncé';
        }
        $db = $q->options->sortBy('position')->values();
        $labelsChanged = $db->count() !== count($d['options']) || $db->contains(fn ($o, $i) => $o->label !== ($d['options'][$i]['label'] ?? null));
        $correctChanged = $db->count() !== count($d['options']) || $db->contains(fn ($o, $i) => (bool) $o->is_correct !== ($d['options'][$i]['correct'] ?? null));
        if ($labelsChanged) {
            $changed[] = 'propositions';
        }
        if ($correctChanged) {
            $changed[] = 'bonnes réponses';
        }
        if ($d['explanation'] !== (string) $q->explanation) {
            $changed[] = 'explication';
        }
        if ($d['source'] !== '' && $d['source'] !== (string) $q->source) {
            $changed[] = 'source';
        }
        if ($d['active'] !== null && $d['active'] !== (bool) $q->is_active && ! $q->isArchived()) {   // une archivée reste inactive
            $changed[] = 'état actif';
        }

        return $changed;
    }

    public function findTheme(string $name): ?Theme
    {
        $key = mb_strtolower($name);

        return Theme::all()->first(fn (Theme $t) => mb_strtolower($t->name) === $key);
    }

    /** Prochain code libre « Q418 », « Q419 »… */
    public function nextCode(): string
    {
        $max = 0;
        foreach (Question::pluck('code') as $c) {
            if (preg_match('/^Q(\d+)$/', $c, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }
        do {
            $code = 'Q'.str_pad((string) ++$max, 3, '0', STR_PAD_LEFT);
        } while (Question::where('code', $code)->exists());

        return $code;
    }

    /**
     * Écrit la question (création ou mise à jour) en une transaction. À appeler après validate().
     * Les propositions sont mises à jour EN PLACE par position : les identifiants d'options, donc les réponses déjà
     * données par les candidats, sont conservés.
     */
    public function save(array $d, ?Question $existing = null): Question
    {
        return DB::transaction(function () use ($d, $existing) {
            $theme = $this->findTheme($d['theme']) ?? Theme::create(['name' => $d['theme'], 'position' => (int) Theme::max('position') + 1]);

            $fields = [
                'theme_id' => $theme->id, 'type' => $d['type'], 'text' => $d['text'], 'explanation' => $d['explanation'],
                'source' => $d['source'] !== '' ? $d['source'] : ($existing?->source ?: self::DEFAULT_SOURCE),
            ];
            if ($d['active'] !== null) {
                $fields['is_active'] = $d['active'];
            }
            if ($existing?->isArchived()) {
                $fields['is_active'] = false;   // règle : une question archivée n'est jamais active
            }

            if ($existing) {
                $existing->update($fields);
                $q = $existing;
            } else {
                $q = Question::create($fields + ['code' => $d['code'] ?? $this->nextCode(), 'is_active' => $d['active'] ?? true]);
            }

            foreach ($d['options'] as $pos => $o) {
                QuestionOption::updateOrCreate(['question_id' => $q->id, 'position' => $pos], ['label' => $o['label'], 'is_correct' => $o['correct']]);
            }
            QuestionOption::where('question_id', $q->id)->where('position', '>=', count($d['options']))->delete();
            $q->unsetRelation('options');
            \Illuminate\Support\Facades\Cache::forget(QuestionPicker::CACHE_KEY);

            return $q->fresh(['theme', 'options']);
        });
    }

    /** Suppression : seulement si la question n'a jamais été posée (sinon l'historique des candidats serait détruit). */
    public function canDelete(Question $q): bool
    {
        return $this->usage($q)['asked'] === 0;
    }

    /** Pré-remplissage d'un formulaire à partir d'une question existante. */
    public function toData(Question $q): array
    {
        return [
            'code' => $q->code, 'theme' => $q->theme->name, 'type' => $q->type, 'text' => $q->text,
            'explanation' => (string) $q->explanation, 'source' => (string) $q->source, 'active' => (bool) $q->is_active,
            'options' => $q->options->sortBy('position')->values()->map(fn ($o) => ['label' => $o->label, 'correct' => (bool) $o->is_correct])->all(),
        ];
    }
}
