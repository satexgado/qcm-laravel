<?php

namespace App\Http\Controllers\Admin;

use App\Exports\QuestionBankExport;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Theme;
use App\Services\BackupService;
use App\Services\BankManager;
use App\Services\QuestionBank;
use App\Services\QuestionBankImport;
use App\Services\QuestionImportStore;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

/** Édition des questions, export et import Excel de la banque. */
class QuestionController extends Controller
{
    public function __construct(private QuestionBank $bank, private QuestionBankImport $import, private BankManager $manager)
    {
    }

    /** Appel du volet de modification rapide de la banque (fetch) : réponses en JSON, sans quitter la liste. */
    private function quick(Request $r): bool
    {
        return $r->header('X-Quick-Edit') === '1';
    }

    // ------------------------------------------------------------------ édition

    /** Formulaire → question normalisée. */
    private function fromRequest(Request $r): array
    {
        $labels = array_slice(array_values(array_filter((array) $r->input('options', []), 'is_scalar')), 0, 20);
        $correct = array_map('intval', array_filter((array) $r->input('correct', []), 'is_scalar'));
        $opts = [];
        foreach ($labels as $i => $l) {
            $opts[] = ['label' => (string) $l, 'correct' => in_array($i, $correct, true)];
        }
        $str = fn (string $k) => is_scalar($r->input($k)) ? (string) $r->input($k) : '';
        $theme = trim($str('new_theme')) !== '' ? $str('new_theme') : $str('theme');

        return QuestionBank::normalize([
            'code' => null, 'theme' => $theme, 'type' => $str('type'), 'text' => $str('text'), 'explanation' => $str('explanation'),
            'source' => $str('source'), 'active' => $r->boolean('is_active'), 'options' => $opts,
        ]);
    }

    private function formView(array $d, ?Question $q, array $errors = [], int $status = 200, string $view = 'admin.question-form')
    {
        $usage = $this->bank->usage($q);

        return response()->view($view, [
            'q' => $q, 'd' => $d, 'themes' => Theme::orderBy('position')->pluck('name')->all(), 'asked' => $usage['asked'], 'open' => $usage['open'],
            'problems' => $errors, 'mode' => $view === 'admin.question-form' ? 'page' : 'panel',
        ], $status);
    }

    /** Erreurs du formulaire : volet = JSON avec le formulaire réaffiché (la saisie est conservée) ; page = formulaire complet. */
    private function invalid(Request $request, array $d, ?Question $q, array $errors)
    {
        if ($this->quick($request)) {
            $html = $this->formView($d, $q, $errors, 422, 'admin._question-editor')->getContent();

            return response()->json(['ok' => false, 'html' => $html], 422);
        }

        return $this->formView($d, $q, $errors, 422);
    }

    /** Formulaire de modification pour le volet de la banque (fragment HTML, sans le cadre de la page). */
    public function panel(Question $question)
    {
        return $this->formView($this->bank->toData($question->load(['theme', 'options'])), $question, [], 200, 'admin._question-editor');
    }

    public function create()
    {
        $d = QuestionBank::normalize([
            'type' => 'u', 'text' => '', 'theme' => Theme::orderBy('position')->value('name') ?? '', 'active' => true,
            'options' => [['label' => '', 'correct' => true], ['label' => '', 'correct' => false], ['label' => '', 'correct' => false], ['label' => '', 'correct' => false]],
        ]);

        return $this->formView($d, null);
    }

    public function store(Request $request)
    {
        $d = $this->fromRequest($request);
        $errors = $this->bank->validate($d);
        if ($errors) {
            return $this->formView($d, null, $errors, 422);
        }
        $q = $this->bank->save($d);

        return redirect()->route('admin.bank', ['q' => $q->code])->with('status', "Question {$q->code} créée.");
    }

    public function edit(Question $question)
    {
        return $this->formView($this->bank->toData($question->load(['theme', 'options'])), $question);
    }

    public function update(Request $request, Question $question)
    {
        $question->load(['theme', 'options']);
        $d = $this->fromRequest($request);
        $d['code'] = $question->code;
        $errors = $this->bank->validate($d, $question);
        if ($errors) {
            return $this->invalid($request, $d, $question, $errors);
        }
        $this->bank->save($d, $question);

        if ($this->quick($request)) {
            session()->flash('status', "Question {$question->code} enregistrée.");

            return response()->json(['ok' => true, 'code' => $question->code]);
        }

        return redirect()->route('admin.bank', ['q' => $question->code])->with('status', "Question {$question->code} enregistrée.");
    }

    /** Dupliquer : ouvre le formulaire « Nouvelle question » pré-rempli. RIEN n'est créé tant que le formulaire n'est pas enregistré. */
    public function duplicate(Question $question)
    {
        $d = $this->bank->toData($question->load(['theme', 'options']));
        $d['code'] = null;
        $d['active'] = true;
        session()->now('status', "Copie de {$question->code} : modifiez le formulaire puis enregistrez pour créer la nouvelle question.");

        return $this->formView($d, null);
    }

    /**
     * Nouvelle version d'une question déjà posée : le formulaire est enregistré comme NOUVELLE question (tout est modifiable,
     * type compris) et l'ancienne est archivée. Les anciens résultats gardent l'ancienne version.
     */
    public function replace(Request $request, Question $question)
    {
        $d = $this->fromRequest($request);
        $errors = $question->isArchived() ? ['Cette question est archivée : restaurez-la avant d\'en créer une nouvelle version.'] : $this->bank->validate($d);
        if ($errors) {
            return $this->invalid($request, $d, $question, $errors);
        }
        $new = $this->manager->replace($question, $d);
        $msg = "Nouvelle version {$new->code} créée ; {$question->code} est archivée (ses anciens résultats sont conservés).";

        if ($this->quick($request)) {
            session()->flash('status', $msg);

            return response()->json(['ok' => true, 'code' => $new->code]);
        }

        return redirect()->route('admin.bank', ['q' => $new->code])->with('status', $msg);
    }

    public function destroy(Question $question)
    {
        if (! $this->bank->canDelete($question)) {
            return back()->with('status', 'Cette question a déjà été posée à des candidats : elle ne peut pas être supprimée (désactivez-la).');
        }
        $code = $question->code;
        $question->delete();

        return redirect()->route('admin.bank')->with('status', "Question $code supprimée.");
    }

    // ------------------------------------------------------------------ export

    public function export(Request $request)
    {
        $f = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'theme' => ['nullable', 'integer'], 'type' => ['nullable', 'in:u,m,v'], 'state' => ['nullable', 'in:on,off'], 'scope' => ['nullable', 'in:all,filtered']]);
        $ids = null;
        if (($f['scope'] ?? 'all') === 'filtered') {
            $ids = app(BankController::class)->filteredIds($f);
        }

        return Excel::download(new QuestionBankExport($ids), 'Banque_QCM_'.now()->format('Y-m-d_H-i').'.xlsx');
    }

    // ------------------------------------------------------------------ import

    public function importForm()
    {
        return view('admin.bank-import', ['total' => Question::count()]);
    }

    public function importUpload(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:5120']], [
            'file.required' => 'Choisissez un fichier Excel (.xlsx).', 'file.max' => 'Le fichier dépasse 5 Mo.', 'file.file' => 'Fichier invalide.',
        ]);
        $file = $request->file('file');
        if (strtolower((string) $file->getClientOriginalExtension()) !== 'xlsx') {
            return back()->withErrors(['file' => 'Seuls les fichiers Excel .xlsx sont acceptés (pas .xls ni .csv).']);
        }

        $parsed = $this->import->parse($file->getRealPath());
        if ($parsed['error']) {
            return back()->withErrors(['file' => $parsed['error']]);
        }

        $token = QuestionImportStore::create($request->user()->id, [
            'file' => mb_substr((string) $file->getClientOriginalName(), 0, 120), 'allow_new_themes' => false,
            'rows' => array_map(fn ($r) => $r + ['orig' => ['data' => $r['data'], 'parse_errors' => $r['parse_errors']], 'exclude' => false], $parsed['rows']),
        ]);

        return redirect()->route('admin.bank.import.preview', $token);
    }

    private function staged(Request $request, string $token): array
    {
        $s = QuestionImportStore::load($token, $request->user()->id);
        abort_if($s === null, 404, "Cet aperçu d'import n'existe plus (30 minutes maximum) : relancez l'import.");

        return $s;
    }

    /**
     * Évalue toutes les lignes (statut, messages) ; détecte les codes en double dans le fichier.
     *
     * @return array<int, array<string, mixed>>
     */
    private function evaluated(array $staged): array
    {
        $allow = (bool) ($staged['allow_new_themes'] ?? false);
        $codes = array_count_values(array_filter(array_map(fn ($r) => $r['data']['code'], $staged['rows'])));
        $out = [];
        foreach ($staged['rows'] as $r) {
            $ev = $this->import->evaluate($r, $allow);
            if ($r['data']['code'] && ($codes[$r['data']['code']] ?? 0) > 1) {
                $ev = ['status' => 'error', 'messages' => array_merge(["Le code {$r['data']['code']} apparaît plusieurs fois dans le fichier."], $ev['messages']), 'changes' => [], 'question_id' => $ev['question_id']];
            }
            $out[] = $r + ['ev' => $ev];
        }

        return $out;
    }

    public function importPreview(Request $request, string $token)
    {
        $staged = $this->staged($request, $token);
        $rows = $this->evaluated($staged);

        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'error' => 0, 'refused' => 0, 'excluded' => 0, 'apply' => 0];
        $unknownThemes = [];
        foreach ($rows as $r) {
            $counts[$r['ev']['status']]++;
            if ($r['exclude']) {
                $counts['excluded']++;
            } elseif (in_array($r['ev']['status'], ['new', 'changed'], true)) {
                $counts['apply']++;
            }
            if ($r['data']['theme'] !== '' && ! $this->bank->findTheme($r['data']['theme'])) {
                $unknownThemes[$r['data']['theme']] = true;
            }
        }

        $show = $request->query('show', 'todo');
        $visible = array_values(array_filter($rows, fn ($r) => match ($show) {
            'all' => true, 'problems' => in_array($r['ev']['status'], ['error', 'refused'], true),
            default => $r['ev']['status'] !== 'unchanged',
        }));
        $perPage = 100;
        $page = max(1, (int) $request->query('page', 1));
        $pager = new LengthAwarePaginator(array_slice($visible, ($page - 1) * $perPage, $perPage), count($visible), $perPage, $page, ['path' => $request->url(), 'query' => ['show' => $show]]);

        return view('admin.bank-import-preview', [
            'token' => $token, 'file' => $staged['file'], 'rows' => $pager, 'counts' => $counts, 'total' => count($rows), 'show' => $show,
            'allowNewThemes' => (bool) $staged['allow_new_themes'], 'unknownThemes' => array_keys($unknownThemes),
            'themes' => Theme::orderBy('position')->pluck('name')->all(), 'edit' => (int) $request->query('edit', 0),
        ]);
    }

    /** Case « Créer les nouveaux thèmes ». */
    public function importSettings(Request $request, string $token)
    {
        $staged = $this->staged($request, $token);
        $staged['allow_new_themes'] = $request->boolean('allow_new_themes');
        QuestionImportStore::write($token, $staged);

        return redirect()->route('admin.bank.import.preview', ['token' => $token, 'show' => $request->query('show', 'todo')]);
    }

    /** Modifier / réinitialiser / exclure une ligne de l'aperçu (la copie de travail seulement : la banque n'est pas touchée). */
    public function importRow(Request $request, string $token, int $n)
    {
        $staged = $this->staged($request, $token);
        $i = array_search($n, array_column($staged['rows'], 'n'), true);
        abort_if($i === false, 404);

        $action = $request->input('action', 'save');
        if ($action === 'save') {
            $d = $this->fromRequest($request);
            $d['code'] = $staged['rows'][$i]['data']['code'];   // le code vient du fichier, pas du navigateur
            $code = $request->input('code');
            if (is_scalar($code) && trim((string) $code) !== '') {
                $d['code'] = strtoupper(trim((string) $code));
            } elseif ($request->has('code')) {
                $d['code'] = null;
            }
            $staged['rows'][$i]['data'] = $d;
            $staged['rows'][$i]['parse_errors'] = [];
            $staged['rows'][$i]['exclude'] = $request->boolean('exclude');
        } elseif ($action === 'reset') {
            $staged['rows'][$i]['data'] = $staged['rows'][$i]['orig']['data'];
            $staged['rows'][$i]['parse_errors'] = $staged['rows'][$i]['orig']['parse_errors'];
            $staged['rows'][$i]['exclude'] = false;
        } elseif ($action === 'toggle') {
            $staged['rows'][$i]['exclude'] = ! $staged['rows'][$i]['exclude'];
        }
        QuestionImportStore::write($token, $staged);

        return redirect()->to(route('admin.bank.import.preview', ['token' => $token, 'show' => $request->query('show', 'todo')]).'#ligne-'.$n);
    }

    public function importApply(Request $request, string $token)
    {
        $staged = $this->staged($request, $token);
        $rows = array_filter($this->evaluated($staged), fn ($r) => ! $r['exclude'] && in_array($r['ev']['status'], ['new', 'changed'], true));
        if (! $rows) {
            return back()->with('status', "Rien à importer : aucune ligne nouvelle ou modifiée n'est valide.");
        }

        // Sauvegarde automatique AVANT toute écriture.
        try {
            app(BackupService::class)->create('avant-import-banque');
        } catch (\Throwable $e) {
            return back()->with('status', "La sauvegarde automatique a échoué, rien n'a été importé : ".$e->getMessage());
        }

        $created = 0;
        $updated = 0;
        DB::transaction(function () use ($rows, &$created, &$updated) {
            foreach ($rows as $r) {
                $existing = $r['data']['code'] ? Question::with(['theme', 'options'])->where('code', $r['data']['code'])->first() : null;
                $this->bank->save($r['data'], $existing);
                $existing ? $updated++ : $created++;
            }
        });
        QuestionImportStore::delete($token);
        \App\Services\Audit::log('bank_import', $staged['file'] ?? null, ['creees' => $created, 'mises_a_jour' => $updated]);

        $skipped = count($staged['rows']) - count($rows);

        return redirect()->route('admin.bank')->with('status', "Import terminé : $created question(s) créée(s), $updated mise(s) à jour".($skipped ? ", $skipped ligne(s) ignorée(s) (inchangées, exclues ou en erreur)" : '').'. Une sauvegarde a été faite avant.');
    }
}
