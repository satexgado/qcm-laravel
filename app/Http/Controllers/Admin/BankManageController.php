<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Theme;
use App\Services\BackupService;
use App\Services\BankFilter;
use App\Services\BankManager;
use Illuminate\Http\Request;

/**
 * Gestion de la banque : thèmes (renommer, fusionner, supprimer) et questions en masse (supprimer, archiver, restaurer, déplacer).
 * Les actions destructives passent par un aperçu d'impact (preview), puis une exécution (apply) qui recalcule tout côté serveur.
 */
class BankManageController extends Controller
{
    private const ACTIONS = ['delete_questions', 'delete_theme', 'merge_theme'];

    public function __construct(private BankManager $manager)
    {
    }

    private function rules(): array
    {
        return BankFilter::rules() + [
            'vue' => ['nullable', 'in:questions,themes,archive'],
            'scope' => ['nullable', 'in:selected,filtered'],
            'ids' => ['nullable', 'array', 'max:1000'], 'ids.*' => ['integer'],
            'theme_id' => ['nullable', 'integer'], 'target_id' => ['nullable', 'integer'],
            'confirm' => ['nullable', 'string', 'max:40'],
        ];
    }

    /** Retour à la banque, dans le même onglet et avec les mêmes filtres. */
    private function backToBank(array $d, ?string $vue = null, ?string $status = null)
    {
        $r = redirect()->route('admin.bank', BankFilter::only($d) + array_filter(['vue' => $vue ?? ($d['vue'] ?? null)]));

        return $status !== null ? $r->with('status', $status) : $r;
    }

    // ------------------------------------------------------------------ aperçu d'impact puis exécution

    public function preview(Request $request)
    {
        $d = $request->validate($this->rules() + ['action' => ['required', 'in:'.implode(',', self::ACTIONS)]]);

        return $this->renderPlan($d['action'], $d);
    }

    private function renderPlan(string $action, array $d, ?string $error = null)
    {
        // Champs à repasser tels quels à l'étape suivante (sans le mot de confirmation, ressaisi à chaque fois).
        $carry = array_filter(array_diff_key($d, ['confirm' => 1]), fn ($v) => $v !== null && $v !== '' && $v !== []);

        $modal = request()->header('X-Modal') === '1';   // fenêtre modale de la banque : fragment HTML ; sinon page complète de secours

        return response()->view($modal ? 'admin._bank-impact-form' : 'admin.bank-impact', [
            'plan' => $this->manager->plan($action, $d), 'carry' => $carry, 'error' => $error, 'word' => BankManager::CONFIRM_WORD, 'modal' => $modal,
            'cancel' => route('admin.bank', BankFilter::only($d) + array_filter(['vue' => $d['vue'] ?? ('delete_theme' === $action || 'merge_theme' === $action ? 'themes' : null)])),
        ], $error ? 422 : 200);
    }

    public function apply(Request $request)
    {
        $d = $request->validate($this->rules() + ['action' => ['required', 'in:'.implode(',', self::ACTIONS)]]);
        $action = $d['action'];
        $d['action'] = $action;

        if ($error = $this->manager->check($action, $d)) {
            return $this->renderPlan($action, $d, $error);
        }

        // Sauvegarde automatique AVANT toute suppression.
        if ($this->manager->plan($action, $d)['backup']) {
            try {
                app(BackupService::class)->create('avant-suppression-banque');
            } catch (\Throwable $e) {
                return $this->renderPlan($action, $d, "La sauvegarde automatique a échoué, rien n'a été modifié : ".$e->getMessage());
            }
        }

        try {
            $message = $this->manager->apply($action, $d);
        } catch (\RuntimeException $e) {
            return $this->renderPlan($action, $d, $e->getMessage());
        }

        $back = $this->backToBank($d, $action === 'delete_questions' ? ($d['vue'] ?? 'questions') : 'themes', $message);
        if (request()->header('X-Modal') === '1') {
            return response()->json(['ok' => true, 'redirect' => $back->getTargetUrl()]);   // le message est déjà en session (flash)
        }

        return $back;
    }

    // ------------------------------------------------------------------ archiver / restaurer / déplacer

    public function archive(Request $request)
    {
        $d = $request->validate($this->rules() + ['restore' => ['nullable', 'boolean']]);
        $ids = $this->manager->resolveIds($d);

        if ($request->boolean('restore')) {
            $n = $this->manager->restore($ids);
            $msg = $n ? $n.' question(s) restaurée(s) : elles sont de nouveau dans la banque, désactivées (réactivez-les quand vous voulez).' : 'Aucune question à restaurer.';
        } else {
            $n = $this->manager->archive($ids);
            $msg = $n ? $n.' question(s) archivée(s) : retirées de la banque et du tirage, historique conservé. Retrouvez-les dans l\'onglet « Archivées ».' : 'Aucune question à archiver.';
        }

        return $this->backToBank($d, null, $msg);
    }

    public function move(Request $request)
    {
        $d = $request->validate($this->rules() + ['target_id' => ['required', 'integer', 'exists:themes,id']]);
        $target = Theme::findOrFail($d['target_id']);
        $r = $this->manager->move($this->manager->resolveIds($d), $target);

        $msg = $r['moved'] ? "{$r['moved']} question(s) déplacée(s) vers « {$target->name} »." : 'Aucune question à déplacer.';
        if ($r['moved'] && $r['asked']) {
            $msg .= " {$r['asked']} d'entre elles ont déjà été posées : leurs anciens résultats « par thème » sont regroupés sous « {$target->name} » (les notes ne changent pas).";
        }

        return $this->backToBank($d, null, $msg);
    }

    // ------------------------------------------------------------------ renommer un thème

    public function renameTheme(Request $request, Theme $theme)
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:300']] + $this->rules());
        $error = $this->manager->renameTheme($theme, $d['name']);

        return $this->backToBank($d, 'themes', $error ?? 'Thème renommé.');
    }
}
