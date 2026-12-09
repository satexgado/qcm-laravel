<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Theme;
use App\Services\BankFilter;
use App\Services\BankManager;
use Illuminate\Http\Request;

class BankController extends Controller
{
    /** Identifiants des questions de la banque correspondant aux filtres (pour l'export Excel des questions affichées). @return array<int> */
    public function filteredIds(array $f): array
    {
        return BankFilter::query($f)->pluck('id')->all();
    }

    public function index(Request $request, BankManager $manager)
    {
        $in = $request->validate(BankFilter::rules() + ['vue' => ['nullable', 'in:questions,themes,archive']]);
        $vue = $in['vue'] ?? 'questions';
        $f = BankFilter::only($in);
        $archive = $vue === 'archive';

        $questions = collect();
        $matching = 0;
        $askedIds = [];
        if ($vue !== 'themes') {
            $questions = BankFilter::query($f, $archive)->with(['theme', 'options'])->orderBy('code')->paginate(40)->withQueryString();
            $matching = $questions->total();
            $askedIds = $manager->askedIds($questions->pluck('id')->all());
        }

        // Thèmes : questions de la banque, archivées, actives et déjà posées.
        $themes = Theme::orderBy('position')->withCount([
            'questions as total_count' => fn ($q) => $q->whereNull('archived_at'),
            'questions as archived_count' => fn ($q) => $q->whereNotNull('archived_at'),
            'questions as active_count' => fn ($q) => $q->where('is_active', true),
            'questions as asked_count' => fn ($q) => $q->whereExists(fn ($s) => $s->from('attempt_questions')->whereColumn('attempt_questions.question_id', 'questions.id')),
        ])->get();

        $typeCounts = Question::query()->whereNull('archived_at')->selectRaw('type, count(*) as total, sum(is_active) as active')->groupBy('type')->get()->keyBy('type');

        return view('admin.bank', [
            'vue' => $vue, 'questions' => $questions, 'themes' => $themes, 'typeCounts' => $typeCounts, 'filters' => $f, 'askedIds' => $askedIds,
            'totalActive' => Question::where('is_active', true)->count(), 'total' => Question::whereNull('archived_at')->count(),
            'archivedTotal' => Question::whereNotNull('archived_at')->count(), 'matching' => $matching,
        ]);
    }

    /** Activer / désactiver un lot : portée = sélection, filtre courant, thème, type ou toute la banque. */
    public function bulk(Request $request)
    {
        $d = $request->validate(BankFilter::rules() + [
            'on' => ['required', 'boolean'],
            'scope' => ['required', 'in:selected,filtered,theme,type,all'],
            'ids' => ['nullable', 'array', 'max:1000'], 'ids.*' => ['integer'],
            'scope_theme' => ['nullable', 'integer'], 'scope_type' => ['nullable', 'in:u,m,v'],
        ]);

        $query = match ($d['scope']) {
            'selected' => Question::query()->whereIn('id', $d['ids'] ?? []),
            'filtered' => BankFilter::query($d),
            'theme' => Question::query()->where('theme_id', $d['scope_theme'] ?? 0),
            'type' => Question::query()->where('type', $d['scope_type'] ?? ''),
            'all' => Question::query(),
        };
        // Une question archivée n'est jamais (ré)activée par ici : il faut d'abord la restaurer.
        $count = $query->whereNull('archived_at')->update(['is_active' => (bool) $d['on'], 'updated_at' => now()]);
        \Illuminate\Support\Facades\Cache::forget(\App\Services\QuestionPicker::CACHE_KEY);   // mise à jour en masse : pas d'évènement de modèle

        return back()->with('status', $count.' question(s) '.($d['on'] ? 'activée(s)' : 'désactivée(s)').'.');
    }

    public function toggle(Question $question)
    {
        if ($question->isArchived()) {
            return back()->with('status', "La question {$question->code} est archivée : restaurez-la avant de l'activer.");
        }
        $question->update(['is_active' => ! $question->is_active]);

        return back();
    }
}
