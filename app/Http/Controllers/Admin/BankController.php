<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Theme;
use App\Services\NameNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class BankController extends Controller
{
    private function filterRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'], 'theme' => ['nullable', 'integer'],
            'type' => ['nullable', 'in:u,m,v'], 'state' => ['nullable', 'in:on,off'],
        ];
    }

    private function filtered(array $f): Builder
    {
        $q = Question::query();
        if (! empty($f['theme'])) {
            $q->where('theme_id', $f['theme']);
        }
        if (! empty($f['type'])) {
            $q->where('type', $f['type']);
        }
        if (! empty($f['state'])) {
            $q->where('is_active', $f['state'] === 'on');
        }
        if (! empty($f['q'])) {
            $term = trim($f['q']);
            $like = '%'.addcslashes($term, '%_\\').'%';
            $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('text', 'like', $like));
        }

        return $q;
    }

    /** Identifiants des questions correspondant aux filtres (pour l'export Excel des questions affichées). @return array<int> */
    public function filteredIds(array $f): array
    {
        return $this->filtered($f)->pluck('id')->all();
    }

    public function index(Request $request)
    {
        $f = $request->validate($this->filterRules());

        $questions = $this->filtered($f)->with(['theme', 'options'])->orderBy('code')->paginate(40)->withQueryString();
        $themes = Theme::orderBy('position')->withCount(['questions', 'questions as active_count' => fn ($q) => $q->where('is_active', true)])->get();

        $typeCounts = Question::query()->selectRaw('type, count(*) as total, sum(is_active) as active')->groupBy('type')->get()->keyBy('type');

        return view('admin.bank', [
            'questions' => $questions, 'themes' => $themes, 'typeCounts' => $typeCounts, 'filters' => $f,
            'totalActive' => Question::where('is_active', true)->count(), 'total' => Question::count(),
            'matching' => $this->filtered($f)->count(),
        ]);
    }

    /** Activer / désactiver un lot : portée = sélection, filtre courant, thème, type ou toute la banque. */
    public function bulk(Request $request)
    {
        $d = $request->validate($this->filterRules() + [
            'on' => ['required', 'boolean'],
            'scope' => ['required', 'in:selected,filtered,theme,type,all'],
            'ids' => ['nullable', 'array', 'max:1000'], 'ids.*' => ['integer'],
            'scope_theme' => ['nullable', 'integer'], 'scope_type' => ['nullable', 'in:u,m,v'],
        ]);

        $query = match ($d['scope']) {
            'selected' => Question::query()->whereIn('id', $d['ids'] ?? []),
            'filtered' => $this->filtered($d),
            'theme' => Question::query()->where('theme_id', $d['scope_theme'] ?? 0),
            'type' => Question::query()->where('type', $d['scope_type'] ?? ''),
            'all' => Question::query(),
        };
        $count = $query->update(['is_active' => (bool) $d['on']]);
        \Illuminate\Support\Facades\Cache::forget(\App\Services\QuestionPicker::CACHE_KEY);   // mise à jour en masse : pas d'évènement de modèle

        return back()->with('status', $count.' question(s) '.($d['on'] ? 'activée(s)' : 'désactivée(s)').'.');
    }

    public function toggle(Question $question)
    {
        $question->update(['is_active' => ! $question->is_active]);

        return back();
    }
}
