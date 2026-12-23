<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\QaQuestion;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyResponse;
use App\Services\Audit;
use App\Services\LiveChannel;
use App\Services\PollingChannel;
use App\Services\QaService;
use App\Services\SurveyException;
use App\Services\SurveyHost;
use App\Services\SurveyResults;
use App\Services\SurveyUrl;
use Illuminate\Http\Request;

/**
 * Pilotage et projection d'une session en direct. Réservé au formateur (groupe /admin) : les participants n'ont aucune route d'action ici.
 * La page interroge /live-data toutes les 2 s : cela prolonge aussi la session du formateur (pas de déconnexion en plein événement).
 */
class SurveyLiveController extends Controller
{
    public function __construct(private SurveyHost $host, private QaService $qa, private LiveChannel $live)
    {
    }

    public function pilot(Survey $survey)
    {
        abort_unless($survey->isDirect(), 404);

        return view('admin.survey-pilot', ['survey' => $survey, 'data' => $this->data($survey), 'joinUrl' => SurveyUrl::join($survey)]);
    }

    public function screen(Survey $survey)
    {
        abort_unless($survey->isDirect(), 404);
        $url = SurveyUrl::join($survey);

        return view('admin.survey-screen', ['survey' => $survey, 'data' => $this->data($survey), 'joinUrl' => $url, 'qr' => SurveyUrl::qr($url)]);
    }

    public function liveData(Survey $survey)
    {
        return response()->json($this->data($survey))->header('Cache-Control', 'no-store');
    }

    /** État complet pour le formateur : tout, y compris les questions en attente de modération et le nombre de réponses. */
    private function data(Survey $s): array
    {
        $s->refresh()->load('currentItem');
        $items = $s->items()->with('options')->get();
        $current = $s->currentItem ? $items->firstWhere('id', $s->current_item_id) : null;
        $counts = SurveyResponse::whereIn('item_id', $items->pluck('id'))->selectRaw('item_id, count(*) c')->groupBy('item_id')->pluck('c', 'item_id');
        $results = $current ? (SurveyResults::forItems(collect([$current]))[$current->id] ?? null) : null;
        $respondents = $s->respondents()->count();

        return [
            'rev' => (int) $s->state_rev,
            'survey' => ['id' => $s->id, 'title' => $s->title, 'status' => $s->status, 'code' => $s->join_code, 'qa_enabled' => $s->qa_enabled, 'qa_locked' => $s->qa_locked,
                'qa_moderation' => $s->qa_moderation, 'anonymity' => $s->anonymity],
            'respondents' => $respondents,
            'poll' => $this->live->pollSeconds($s, $respondents),
            'current' => $current ? PollingChannel::publicItem($current) + ['answers' => (int) ($counts[$current->id] ?? 0)] : null,
            'results' => $results,
            'items' => $items->map(fn (SurveyItem $i) => ['id' => $i->id, 'position' => $i->position, 'type' => $i->type, 'text' => $i->text, 'status' => $i->status,
                'results_shown' => $i->results_shown, 'answers' => (int) ($counts[$i->id] ?? 0)])->values()->all(),
            'qa' => $s->qa_enabled ? $s->qaQuestions()->where('status', '!=', QaQuestion::HIDDEN)->orderByRaw("status = 'repondue'")->orderByRaw("status = 'en_attente' desc")
                ->orderByDesc('votes_count')->orderBy('id')->limit(150)->get()
                ->map(fn ($q) => ['id' => $q->id, 'text' => $q->text, 'author' => $q->author_name, 'votes' => $q->votes_count, 'status' => $q->status, 'on_screen' => $q->on_screen])->all() : [],
            'qa_hidden' => $s->qa_enabled ? $s->qaQuestions()->where('status', QaQuestion::HIDDEN)->count() : 0,
        ];
    }

    /** Actions de l'animateur. Renvoie le nouvel état complet (le pilotage se met à jour sans attendre le prochain relevé). */
    public function act(Request $request, Survey $survey)
    {
        $d = $request->validate([
            'action' => ['required', 'in:start,open_item,close_item,show_results,hide_results,next,end,qa_lock,qa_unlock'],
            'item_id' => ['nullable', 'integer'],
        ]);
        try {
            match ($d['action']) {
                'start' => $this->host->start($survey),
                'open_item' => $this->host->openItem($survey, SurveyItem::where('survey_id', $survey->id)->findOrFail((int) ($d['item_id'] ?? 0))),
                'close_item' => $this->host->closeItem($survey),
                'show_results' => $this->host->showResults($survey, true),
                'hide_results' => $this->host->showResults($survey, false),
                'next' => $this->host->next($survey),
                'end' => $this->host->end($survey),
                'qa_lock' => $this->host->setQaLocked($survey, true),
                'qa_unlock' => $this->host->setQaLocked($survey, false),
            };
        } catch (SurveyException $e) {
            return response()->json(['message' => $e->getMessage(), 'reason' => $e->reason, 'data' => $this->data($survey)], $e->status);
        }
        if ($d['action'] === 'start') {
            Audit::log('survey_live_started', $survey->title, ['id' => $survey->id]);
        } elseif ($d['action'] === 'end') {
            Audit::log('survey_live_ended', $survey->title, ['id' => $survey->id]);
        }

        return response()->json($this->data($survey))->header('Cache-Control', 'no-store');
    }

    public function moderate(Request $request, Survey $survey, QaQuestion $qa)
    {
        $action = $request->validate(['action' => ['required', 'in:publish,hide,answer,unanswer,screen,unscreen']])['action'];
        try {
            $this->qa->moderate($survey, $qa, $action);
        } catch (SurveyException $e) {
            return response()->json(['message' => $e->getMessage(), 'data' => $this->data($survey)], $e->status);
        }
        if ($action === 'hide') {
            Audit::log('qa_moderated', $survey->title, ['qa' => $qa->id, 'action' => 'masquée']);
        }

        return response()->json($this->data($survey))->header('Cache-Control', 'no-store');
    }

    /** Masque (ou ré-affiche) une réponse libre ou un mot du nuage : elle disparaît des résultats et de la projection. */
    public function hideResponse(Request $request, Survey $survey, SurveyResponse $response)
    {
        abort_unless($response->item && $response->item->survey_id === $survey->id, 404);
        $hidden = $request->boolean('hidden', true);
        $response->update(['hidden' => $hidden]);
        $this->live->hostChanged($survey);
        Audit::log('survey_response_hidden', $survey->title, ['response' => $response->id, 'masquee' => $hidden]);

        return back()->with('status', $hidden ? 'Réponse masquée.' : 'Réponse ré-affichée.');
    }
}
