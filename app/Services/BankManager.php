<?php

namespace App\Services;

use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Theme;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Gestion de la banque : thèmes (renommer, fusionner, supprimer) et questions (supprimer, archiver, déplacer, dupliquer, remplacer).
 *
 * Principe : l'HISTORIQUE DES CANDIDATS N'EST JAMAIS DÉTRUIT. Une question déjà posée (présente dans attempt_questions) ne se supprime pas :
 * on l'archive (hors tirage, cachée, restaurable). Un thème dont une question a déjà été posée ne se supprime pas non plus.
 * Chaque action destructive est précédée d'un aperçu d'impact (plan()) et recalculée au moment de l'exécution (apply) :
 * on ne se fie jamais à ce que l'écran a montré.
 */
class BankManager
{
    /** À partir de ce nombre de suppressions (ou pour tout thème non vide), il faut taper le mot de confirmation. */
    public const TYPED_THRESHOLD = 20;

    public const CONFIRM_WORD = 'SUPPRIMER';

    public function __construct(private QuestionBank $bank)
    {
    }

    // ------------------------------------------------------------------ ciblage

    /** Questions visées : la sélection, ou toutes celles qui correspondent aux filtres (toutes pages). @return array<int> */
    public function resolveIds(array $d): array
    {
        $archivedView = ($d['vue'] ?? '') === 'archive';
        if (($d['scope'] ?? 'selected') === 'filtered') {
            $ids = BankFilter::query($d, $archivedView)->pluck('id')->all();
        } else {
            $ids = $this->chunked(array_map('intval', (array) ($d['ids'] ?? [])), fn ($c) => Question::whereIn('id', $c)->pluck('id')->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** Parmi ces questions, celles déjà posées à au moins un candidat. @return array<int> */
    public function askedIds(array $ids): array
    {
        return $this->chunked($ids, fn ($c) => DB::table('attempt_questions')->whereIn('question_id', $c)->distinct()->pluck('question_id')->map(fn ($i) => (int) $i)->all());
    }

    /** @return array{questions:int, asked:int, attempts:int} questions du thème (archivées comprises), déjà posées, tentatives concernées */
    public function themeStats(Theme $t): array
    {
        return [
            'questions' => Question::where('theme_id', $t->id)->count(),
            'asked' => Question::where('theme_id', $t->id)
                ->whereExists(fn ($s) => $s->from('attempt_questions')->whereColumn('attempt_questions.question_id', 'questions.id'))->count(),
            'attempts' => (int) DB::table('attempt_questions as aq')->join('questions as q', 'q.id', '=', 'aq.question_id')
                ->where('q.theme_id', $t->id)->distinct()->count('aq.attempt_id'),
        ];
    }

    // ------------------------------------------------------------------ aperçu d'impact

    /**
     * Ce qui va se passer, sans rien écrire.
     *
     * @param  string  $action  delete_questions | delete_theme | merge_theme
     * @return array{action:string, title:string, intro:string, rows:array<int, array{n:int, kind:string, label:string}>, blocked:?string, typed:bool, backup:bool, confirm:string}
     */
    public function plan(string $action, array $d): array
    {
        $plan = ['action' => $action, 'title' => '', 'intro' => '', 'rows' => [], 'blocked' => null, 'typed' => false, 'backup' => false, 'confirm' => 'Confirmer'];

        if ($action === 'delete_questions') {
            $ids = $this->resolveIds($d);
            $asked = $this->askedIds($ids);
            $delete = count($ids) - count($asked);
            $plan['title'] = 'Supprimer '.$this->plural(count($ids), 'question');
            $plan['intro'] = 'Voici ce qui va se passer.';
            $plan['rows'][] = ['n' => $delete, 'kind' => 'bad', 'label' => $this->plural($delete, 'question', false).' supprimée'.($delete > 1 ? 's' : '').' définitivement (jamais posée'.($delete > 1 ? 's' : '').' à un candidat)'];
            if ($asked) {
                $plan['rows'][] = ['n' => count($asked), 'kind' => 'warn', 'label' => $this->plural(count($asked), 'question', false).' conservée'.(count($asked) > 1 ? 's' : '').' : déjà posée'.(count($asked) > 1 ? 's' : '').' à des candidats, leur historique reste intact. Pour les retirer de la banque, utilisez « Archiver ».'];
            }
            if ($delete === 0) {
                $plan['blocked'] = count($ids) === 0 ? 'Aucune question ne correspond.' : 'Rien à supprimer : toutes ces questions ont déjà été posées. Archivez-les pour les retirer de la banque.';
            }
            $plan['typed'] = $delete >= self::TYPED_THRESHOLD;
            $plan['backup'] = $delete > 0;
            $plan['confirm'] = 'Supprimer '.$this->plural($delete, 'question');
        } elseif ($action === 'delete_theme') {
            $t = Theme::find($d['theme_id'] ?? 0);
            if (! $t) {
                $plan['blocked'] = 'Ce thème n\'existe plus.';

                return $plan;
            }
            $s = $this->themeStats($t);
            $plan['title'] = "Supprimer le thème « {$t->name} »";
            $plan['intro'] = 'Voici ce qui va se passer.';
            if ($s['asked'] > 0) {
                $plan['rows'][] = ['n' => $s['asked'], 'kind' => 'warn', 'label' => $this->plural($s['asked'], 'question', false).' de ce thème '.($s['asked'] > 1 ? 'ont' : 'a').' déjà été posée'.($s['asked'] > 1 ? 's' : '').' ('.$this->plural($s['attempts'], 'tentative').')'];
                $plan['blocked'] = 'Ce thème ne peut pas être supprimé : cela effacerait les résultats des candidats. Archivez ses questions, ou fusionnez-le dans un autre thème.';
            } else {
                $plan['rows'][] = ['n' => $s['questions'], 'kind' => 'bad', 'label' => $this->plural($s['questions'], 'question', false).' supprimée'.($s['questions'] > 1 ? 's' : '').' avec le thème (jamais posée'.($s['questions'] > 1 ? 's' : '').')'];
            }
            $plan['typed'] = $s['questions'] > 0;
            $plan['backup'] = $s['questions'] > 0;
            $plan['confirm'] = 'Supprimer le thème';
        } elseif ($action === 'merge_theme') {
            $src = Theme::find($d['theme_id'] ?? 0);
            $dst = Theme::find($d['target_id'] ?? 0);
            if (! $src || ! $dst) {
                $plan['blocked'] = 'Thème introuvable.';

                return $plan;
            }
            $plan['title'] = "Fusionner « {$src->name} » dans « {$dst->name} »";
            $plan['intro'] = 'Voici ce qui va se passer.';
            if ($src->id === $dst->id) {
                $plan['blocked'] = 'Choisissez un autre thème de destination.';

                return $plan;
            }
            $s = $this->themeStats($src);
            $plan['rows'][] = ['n' => $s['questions'], 'kind' => 'neutral', 'label' => $this->plural($s['questions'], 'question', false).' déplacée'.($s['questions'] > 1 ? 's' : '')." vers « {$dst->name} » (archivées comprises)"];
            $plan['rows'][] = ['n' => 1, 'kind' => 'bad', 'label' => "thème « {$src->name} » supprimé (il sera vide)"];
            if ($s['attempts'] > 0) {
                $plan['rows'][] = ['n' => $s['attempts'], 'kind' => 'warn', 'label' => $this->plural($s['attempts'], 'tentative', false)." passée".($s['attempts'] > 1 ? 's' : '')." : leurs résultats « par thème » seront regroupés sous « {$dst->name} » (les notes ne changent pas)"];
            }
            $plan['backup'] = true;
            $plan['confirm'] = 'Fusionner les thèmes';
        } else {
            $plan['blocked'] = 'Action inconnue.';
        }

        return $plan;
    }

    /** Pourquoi l'action ne peut pas être exécutée maintenant (null = elle peut). Le plan est recalculé : on ne se fie pas à l'aperçu affiché. */
    public function check(string $action, array $d): ?string
    {
        $plan = $this->plan($action, $d);
        if ($plan['blocked']) {
            return $plan['blocked'];
        }
        if ($plan['typed'] && trim((string) ($d['confirm'] ?? '')) !== self::CONFIRM_WORD) {
            return 'Tapez « '.self::CONFIRM_WORD.' » dans la case pour confirmer.';
        }

        return null;
    }

    /**
     * Exécute l'action. Retourne le message à afficher ; lève une RuntimeException si l'action est refusée.
     *
     * @throws \RuntimeException
     */
    public function apply(string $action, array $d): string
    {
        if ($error = $this->check($action, $d)) {
            throw new \RuntimeException($error);
        }

        return match ($action) {
            'delete_questions' => $this->deleteQuestions($this->resolveIds($d)),
            'delete_theme' => $this->deleteTheme(Theme::findOrFail($d['theme_id'])),
            'merge_theme' => $this->mergeTheme(Theme::findOrFail($d['theme_id']), Theme::findOrFail($d['target_id'])),
        };
    }

    // ------------------------------------------------------------------ questions

    /** Supprime les questions jamais posées parmi $ids ; les autres sont conservées. */
    public function deleteQuestions(array $ids): string
    {
        $asked = $this->askedIds($ids);
        $del = array_values(array_diff($ids, $asked));
        $codes = [];
        DB::transaction(function () use ($del, &$codes) {
            foreach (array_chunk($del, 500) as $c) {
                $codes = array_merge($codes, Question::whereIn('id', $c)->pluck('code')->all());
                QuestionOption::whereIn('question_id', $c)->delete();
                Question::whereIn('id', $c)->delete();
            }
        });
        $this->forgetCache();
        if ($del) {
            Audit::log('questions_deleted', count($del).' question(s)', ['codes' => array_slice($codes, 0, 40), 'conservées' => count($asked)]);
        }

        return $this->plural(count($del), 'question').' supprimée'.(count($del) > 1 ? 's' : '').'.'
            .($asked ? ' '.$this->plural(count($asked), 'question').' déjà posée'.(count($asked) > 1 ? 's' : '').' conservée'.(count($asked) > 1 ? 's' : '').' (archivez-les pour les retirer).' : '');
    }

    /** Archive : retire de la banque et du tirage (désactivée), historique intact. @return int nombre de questions archivées */
    public function archive(array $ids, bool $audit = true): int
    {
        $n = $this->chunked($ids, fn ($c) => [Question::whereIn('id', $c)->whereNull('archived_at')->update(['is_active' => false, 'archived_at' => now(), 'updated_at' => now()])]);
        $n = array_sum($n);
        $this->forgetCache();
        if ($n && $audit) {
            Audit::log('questions_archived', $n.' question(s)');
        }

        return $n;
    }

    /** Restaure : de nouveau dans la banque, mais DÉSACTIVÉE (le formateur la réactive quand il le décide). */
    public function restore(array $ids): int
    {
        $n = array_sum($this->chunked($ids, fn ($c) => [Question::whereIn('id', $c)->whereNotNull('archived_at')->update(['archived_at' => null, 'updated_at' => now()])]));
        $this->forgetCache();
        if ($n) {
            Audit::log('questions_restored', $n.' question(s)');
        }

        return $n;
    }

    /** Déplace vers un thème. @return array{moved:int, asked:int} */
    public function move(array $ids, Theme $target): array
    {
        $moved = array_sum($this->chunked($ids, fn ($c) => [Question::whereIn('id', $c)->where('theme_id', '!=', $target->id)->update(['theme_id' => $target->id, 'updated_at' => now()])]));
        $this->forgetCache();
        $asked = count($this->askedIds($ids));
        if ($moved) {
            Audit::log('questions_moved', "{$moved} question(s) → {$target->name}");
        }

        return ['moved' => $moved, 'asked' => $asked];
    }

    /** Copie d'une question (nouveau code, DÉSACTIVÉE) : point de départ d'une variante. */
    public function duplicate(Question $q): Question
    {
        $q->loadMissing(['theme', 'options']);
        $d = $this->bank->toData($q);
        $d['code'] = null;
        $d['active'] = false;
        $new = $this->bank->save($d);
        Audit::log('question_duplicated', $new->code, ['depuis' => $q->code]);

        return $new;
    }

    /**
     * Nouvelle version d'une question déjà posée : la copie modifiée est créée (nouveau code), l'ancienne est archivée.
     * Les anciens résultats gardent l'ancienne version telle qu'elle a été posée. $d doit avoir été validée comme une NOUVELLE question.
     */
    public function replace(Question $old, array $d): Question
    {
        return DB::transaction(function () use ($old, $d) {
            $d['code'] = null;
            $new = $this->bank->save($d);
            $this->archive([$old->id], false);
            Audit::log('question_replaced', $new->code, ['remplace' => $old->code]);

            return $new;
        });
    }

    // ------------------------------------------------------------------ thèmes

    /** Renomme. @return ?string message d'erreur (null = fait) */
    public function renameTheme(Theme $t, string $name): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') {
            return 'Le nom du thème ne peut pas être vide.';
        }
        if (mb_strlen($name) > 120) {
            return 'Le nom du thème est limité à 120 caractères.';
        }
        $other = $this->bank->findTheme($name);   // insensible à la casse : l'import Excel retrouve les thèmes ainsi
        if ($other && $other->id !== $t->id) {
            return "Un thème « {$other->name} » existe déjà : choisissez un autre nom, ou fusionnez les deux thèmes.";
        }
        if ($name !== $t->name) {
            $old = $t->name;
            $t->update(['name' => $name]);
            Audit::log('theme_renamed', $name, ['avant' => $old]);
        }

        return null;
    }

    public function mergeTheme(Theme $src, Theme $dst): string
    {
        $n = DB::transaction(function () use ($src, $dst) {
            $n = Question::where('theme_id', $src->id)->update(['theme_id' => $dst->id, 'updated_at' => now()]);
            $src->delete();

            return $n;
        });
        $this->forgetCache();
        Audit::log('theme_merged', "{$src->name} → {$dst->name}", ['questions' => $n]);

        return "Thème « {$src->name} » fusionné dans « {$dst->name} » : ".$this->plural($n, 'question').' déplacée'.($n > 1 ? 's' : '').'.';
    }

    public function deleteTheme(Theme $t): string
    {
        $s = $this->themeStats($t);
        if ($s['asked'] > 0) {
            throw new \RuntimeException('Ce thème contient des questions déjà posées : il ne peut pas être supprimé.');
        }
        DB::transaction(function () use ($t) {
            $ids = Question::where('theme_id', $t->id)->pluck('id')->all();
            foreach (array_chunk($ids, 500) as $c) {
                QuestionOption::whereIn('question_id', $c)->delete();
                Question::whereIn('id', $c)->delete();
            }
            $t->delete();
        });
        $this->forgetCache();
        Audit::log('theme_deleted', $t->name, ['questions' => $s['questions']]);

        return "Thème « {$t->name} » supprimé".($s['questions'] ? ' avec '.$this->plural($s['questions'], 'question') : '').'.';
    }

    // ------------------------------------------------------------------ outils

    private function forgetCache(): void
    {
        Cache::forget(QuestionPicker::CACHE_KEY);   // les mises à jour en masse ne déclenchent pas les évènements du modèle
    }

    /** @param callable(array<int>): array<int, mixed> $fn */
    private function chunked(array $ids, callable $fn): array
    {
        $out = [];
        foreach (array_chunk($ids, 500) as $c) {
            $out = array_merge($out, $fn($c));
        }

        return $out;
    }

    /** « 1 question », « 3 questions » ; $withNumber = false : « question(s) » accordé sans le nombre n'est pas utilisé ici, on garde le nombre à part. */
    private function plural(int $n, string $word, bool $withNumber = true): string
    {
        $w = $n > 1 ? $word.'s' : $word;

        return $withNumber ? "{$n} {$w}" : $w;
    }
}
