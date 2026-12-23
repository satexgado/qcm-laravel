<?php

namespace App\Http\Controllers\Admin;

use App\Exports\SurveyExport;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Services\Audit;
use App\Services\BackupService;
use App\Services\SurveyEditor;
use App\Services\SurveyResults;
use App\Services\SurveyText;
use App\Services\SurveyUrl;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

/** Espace formateur : liste, éditeur, ouverture/fermeture, archivage, suppression, résultats et exports des sondages. */
class SurveyController extends Controller
{
    public function __construct(private SurveyEditor $editor)
    {
    }

    public function index(Request $request)
    {
        $q = Survey::query()->withCount(['items', 'respondents'])->orderByDesc('id');
        $archived = $request->boolean('archived');
        $archived ? $q->whereNotNull('archived_at') : $q->notArchived();
        if (in_array($request->query('status'), Survey::STATUSES, true)) {
            $q->where('status', $request->query('status'));
        }
        if (in_array($request->query('mode'), Survey::MODES, true)) {
            $q->where('mode', $request->query('mode'));
        }
        if (($term = trim((string) $request->query('q'))) !== '') {
            $q->where('title', 'like', '%'.addcslashes($term, '%_\\').'%');
        }

        return view('admin.surveys', [
            'surveys' => $q->limit(300)->get(), 'archived' => $archived, 'filters' => ['q' => $term, 'status' => $request->query('status'), 'mode' => $request->query('mode')],
            'base' => SurveyUrl::base(), 'banned' => (string) Setting::get('survey_banned_words', ''),
            'archivedCount' => Survey::whereNotNull('archived_at')->count(),
        ]);
    }

    public function create()
    {
        return view('admin.survey-form', $this->formData(new Survey(['mode' => Survey::MODE_QUESTIONNAIRE, 'anonymity' => Survey::ANON,
            'results_policy' => Survey::RESULTS_HOST, 'qa_moderation' => Survey::QA_DIRECT])));
    }

    public function store(Request $request)
    {
        $data = $request->validate(SurveyEditor::rules(), SurveyEditor::messages());
        $survey = $this->editor->save(new Survey, $data);
        Audit::log('survey_created', $survey->title, ['id' => $survey->id, 'mode' => $survey->mode]);

        return redirect()->route('admin.surveys.edit', $survey)->with('status', 'Sondage créé : code '.$survey->join_code.'.');
    }

    public function edit(Survey $survey)
    {
        return view('admin.survey-form', $this->formData($survey));
    }

    public function update(Request $request, Survey $survey)
    {
        $data = $request->validate(SurveyEditor::rules(), SurveyEditor::messages());
        $this->editor->save($survey, $data);
        Audit::log('survey_updated', $survey->title, ['id' => $survey->id]);

        return redirect()->route('admin.surveys.edit', $survey)->with('status', 'Sondage enregistré.');
    }

    private function formData(Survey $s): array
    {
        $items = $s->exists ? $s->items()->with('options')->get() : collect();

        return [
            'survey' => $s,
            'locked' => SurveyEditor::hasResponses($s),
            'started' => $s->exists && $s->opened_at !== null,
            'initial' => $items->map(fn (SurveyItem $i) => [
                'id' => $i->id, 'type' => $i->type, 'text' => $i->text, 'help' => $i->help ?? '', 'required' => (bool) $i->required,
                'max_choices' => $i->config['max_choices'] ?? '', 'low_label' => $i->config['low_label'] ?? '', 'high_label' => $i->config['high_label'] ?? '',
                'options' => $i->options->pluck('label')->all(), 'existing' => true,
            ])->values()->all(),
            'joinUrl' => $s->exists ? SurveyUrl::join($s) : null,
        ];
    }

    public function duplicate(Survey $survey)
    {
        $copy = $this->editor->duplicate($survey);
        Audit::log('survey_duplicated', $survey->title, ['id' => $survey->id, 'copy' => $copy->id]);

        return redirect()->route('admin.surveys.edit', $copy)->with('status', 'Copie créée (brouillon, nouveau code '.$copy->join_code.').');
    }

    /** Questionnaire : ouvrir, fermer, rouvrir. (La session en direct se démarre depuis le pilotage.) */
    public function status(Request $request, Survey $survey)
    {
        $action = $request->validate(['action' => ['required', 'in:open,close']])['action'];
        if ($survey->isArchived()) {
            return back()->withErrors(['survey' => 'Restaurez ce sondage avant de le rouvrir.']);
        }
        if ($action === 'open') {
            if (! SurveyEditor::canOpen($survey)) {
                return back()->withErrors(['survey' => 'Ajoutez au moins une question avant d\'ouvrir le sondage.']);
            }
            $survey->update(['status' => Survey::OPEN, 'opened_at' => $survey->opened_at ?? now(), 'closed_at' => null]);
            Audit::log('survey_opened', $survey->title, ['id' => $survey->id]);

            return back()->with('status', 'Sondage ouvert : code '.$survey->join_code.'.');
        }
        $survey->update(['status' => Survey::CLOSED, 'closed_at' => now()]);
        Audit::log('survey_closed', $survey->title, ['id' => $survey->id]);

        return back()->with('status', 'Sondage fermé.');
    }

    public function archive(Survey $survey)
    {
        $survey->update(['archived_at' => now(), 'status' => $survey->status === Survey::OPEN ? Survey::CLOSED : $survey->status, 'closed_at' => $survey->status === Survey::OPEN ? now() : $survey->closed_at]);
        Audit::log('survey_archived', $survey->title, ['id' => $survey->id]);

        return redirect()->route('admin.surveys')->with('status', 'Sondage archivé (ses résultats sont conservés).');
    }

    public function restore(Survey $survey)
    {
        $survey->update(['archived_at' => null]);
        Audit::log('survey_restored', $survey->title, ['id' => $survey->id]);

        return redirect()->route('admin.surveys')->with('status', 'Sondage restauré.');
    }

    public function destroy(Request $request, Survey $survey)
    {
        $hasData = $survey->respondents()->exists() || $survey->qaQuestions()->exists();
        if ($hasData && $request->input('word') !== 'SUPPRIMER') {
            return back()->withErrors(['survey' => 'Ce sondage contient des réponses : tapez SUPPRIMER pour confirmer, ou archivez-le pour le conserver.']);
        }
        if ($hasData) {
            try {
                app(BackupService::class)->create('avant-suppression-sondage');   // filet de sécurité avant d'effacer des réponses
            } catch (\Throwable $e) {
                return back()->withErrors(['survey' => "La sauvegarde automatique a échoué, rien n'a été supprimé : ".$e->getMessage()]);
            }
        }
        $title = $survey->title;
        $survey->delete();
        Audit::log('survey_deleted', $title, ['id' => $survey->id, 'avec_reponses' => $hasData]);

        return redirect()->route('admin.surveys')->with('status', 'Sondage supprimé.');
    }

    public function results(Survey $survey)
    {
        return view('admin.survey-results', ['survey' => $survey, 'r' => SurveyResults::forSurvey($survey)]);
    }

    public function export(Survey $survey)
    {
        return Excel::download(new SurveyExport($survey), 'Sondage_'.Str::slug($survey->title, '_').'_'.now()->format('Y-m-d').'.xlsx');
    }

    public function pdf(Survey $survey)
    {
        $logoPath = Setting::get('logo_path');
        $logo = null;
        if ($logoPath && \Illuminate\Support\Facades\Storage::disk('public')->exists($logoPath)) {
            $logo = 'data:image/png;base64,'.base64_encode(\Illuminate\Support\Facades\Storage::disk('public')->get($logoPath));
        }
        $pdf = Pdf::loadView('pdf.survey', ['survey' => $survey, 'r' => SurveyResults::forSurvey($survey), 'title' => Setting::get('title'), 'logo' => $logo])
            ->setPaper('a4')->setOption(['enable_font_subsetting' => true]);

        return $pdf->download('Sondage_'.Str::slug($survey->title, '_').'.pdf');
    }

    /** Mots masqués (Q&R, réponses libres, nuage de mots) : un par ligne ou séparés par des virgules. */
    public function words(Request $request)
    {
        $raw = $request->validate(['words' => ['nullable', 'string', 'max:5000']])['words'] ?? '';
        Setting::set('survey_banned_words', implode("\n", array_map(fn ($w) => SurveyText::clean($w, 60), preg_split('/[\r\n,;]+/', $raw) ?: [])));
        Audit::log('survey_words_updated');

        return back()->with('status', 'Mots masqués enregistrés.');
    }
}
