<?php

namespace App\Http\Controllers;

use App\Models\QaQuestion;
use App\Models\Survey;
use App\Models\SurveyRespondent;
use App\Services\QaService;
use App\Services\SurveyAnswers;
use App\Services\SurveyCode;
use App\Services\SurveyException;
use App\Services\SurveyState;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PDOException;

/**
 * Côté participant. Les pages (/s, /s/{code}) sont ordinaires ; l'API JSON est SANS session ni cookie, comme `attempt/{token}/sync` :
 * l'appareil s'identifie par un jeton dans l'en-tête `X-Device` (jamais dans l'adresse, qui finit dans les journaux). Cet en-tête
 * personnalisé sert aussi de protection contre les requêtes venues d'un autre site : le navigateur ne l'enverrait pas sans autorisation (CORS).
 */
class SurveyPublicController extends Controller
{
    public function __construct(private SurveyAnswers $answers, private QaService $qa, private SurveyState $state)
    {
    }

    // ------------------------------------------------------------------ pages

    public function enter()
    {
        return view('participant.survey-enter');
    }

    public function lookup(Request $request)
    {
        $key = 'survey-code:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) {
            return back()->withInput()->withErrors(['code' => "Trop d'essais. Réessayez dans ".(int) ceil(RateLimiter::availableIn($key) / 60).' minute(s).']);
        }
        $code = SurveyCode::normalize($request->input('code'));
        if (! $code || ! Survey::where('join_code', $code)->notArchived()->exists()) {
            RateLimiter::hit($key, 300);

            return back()->withInput()->withErrors(['code' => 'Code inconnu. Vérifiez le code affiché à l\'écran.']);
        }

        return redirect()->route('survey.show', $code);
    }

    public function show(string $code)
    {
        $survey = $this->find($code) ?? abort(404);

        return view('participant.survey', [
            'survey' => $survey,
            'cfg' => [
                'code' => $survey->join_code,
                'state' => route('survey.state', $survey->join_code), 'join' => route('survey.join', $survey->join_code),
                'answer' => route('survey.answer', $survey->join_code), 'complete' => route('survey.complete', $survey->join_code),
                'ask' => route('survey.ask', $survey->join_code), 'vote' => route('survey.vote', [$survey->join_code, '__ID__']),
            ],
        ]);
    }

    // ------------------------------------------------------------------ API JSON sans session

    public function stateJson(Request $request, string $code): JsonResponse|\Illuminate\Http\Response
    {
        $survey = $this->find($code);
        if (! $survey) {
            return $this->fail(new SurveyException('inconnu', 404, 'Sondage inconnu.'));
        }
        $r = SurveyRespondent::findByToken($survey->id, $request->header('X-Device'));
        [$state, $poll] = $this->state->for($survey, $r, $request->query('v'));

        return $this->wrap($state === null ? response()->noContent() : response()->json($state), $poll);
    }

    public function join(Request $request, string $code): JsonResponse
    {
        $survey = $this->find($code);
        if (! $survey) {
            return $this->fail(new SurveyException('inconnu', 404, 'Sondage inconnu.'));
        }
        $key = 'survey-join:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 120)) {
            return $this->fail(new SurveyException('trop_vite', 429, 'Trop de connexions : réessayez dans un instant.'));
        }
        RateLimiter::hit($key, 60);

        $d = $request->validate(['first_name' => ['nullable', 'string', 'max:120'], 'last_name' => ['nullable', 'string', 'max:120']]);
        try {
            $r = $this->answers->join($survey, (string) $request->header('X-Device'), $d['first_name'] ?? null, $d['last_name'] ?? null, $request->ip());
        } catch (SurveyException $e) {
            return $this->fail($e);
        } catch (PDOException $e) {
            return $this->busy($e);
        }
        [$state, $poll] = $this->state->for($survey, $r, null);

        return $this->wrap(response()->json($state), $poll);
    }

    public function answer(Request $request, string $code): JsonResponse
    {
        return $this->withRespondent($request, $code, function (Survey $s, SurveyRespondent $r) use ($request) {
            $d = $request->validate(['item_id' => ['required', 'integer'], 'options' => ['nullable', 'array', 'max:20'], 'options.*' => ['integer'], 'number' => ['nullable'],
                'text' => ['nullable', 'string', 'max:2000'], 'words' => ['nullable', 'array', 'max:10'], 'words.*' => ['nullable', 'string', 'max:200']]);
            $this->answers->answer($s, $r, (int) $d['item_id'], $d);

            return response()->json(['ok' => true]);
        });
    }

    public function complete(Request $request, string $code): JsonResponse
    {
        return $this->withRespondent($request, $code, function (Survey $s, SurveyRespondent $r) {
            $this->answers->complete($s, $r);

            return response()->json(['ok' => true]);
        });
    }

    public function ask(Request $request, string $code): JsonResponse
    {
        return $this->withRespondent($request, $code, function (Survey $s, SurveyRespondent $r) use ($request) {
            $d = $request->validate(['text' => ['required', 'string', 'max:2000']]);
            $q = $this->qa->ask($s, $r, $d['text']);

            return response()->json(['ok' => true, 'pending' => $q->status === QaQuestion::PENDING]);
        });
    }

    public function vote(Request $request, string $code, int $qa): JsonResponse
    {
        return $this->withRespondent($request, $code, function (Survey $s, SurveyRespondent $r) use ($request, $qa) {
            $on = $request->validate(['voted' => ['required', 'boolean']])['voted'];
            $q = QaQuestion::where('survey_id', $s->id)->find($qa) ?? throw new SurveyException('question', 404, 'Question inconnue.');

            return response()->json(['ok' => true, 'votes' => $this->qa->vote($s, $r, $q, (bool) $on)]);
        });
    }

    // ------------------------------------------------------------------ utilitaires

    private function find(string $code): ?Survey
    {
        $code = SurveyCode::normalize($code);

        return $code ? Survey::where('join_code', $code)->notArchived()->first() : null;
    }

    /** Identifie l'appareil, exécute l'action, transforme un refus métier en réponse JSON claire. */
    private function withRespondent(Request $request, string $code, \Closure $action): JsonResponse
    {
        $survey = $this->find($code);
        if (! $survey) {
            return $this->fail(new SurveyException('inconnu', 404, 'Sondage inconnu.'));
        }
        $r = SurveyRespondent::findByToken($survey->id, $request->header('X-Device'));
        if (! $r) {
            return $this->fail(new SurveyException('non_inscrit', 404, 'Appareil non inscrit : rechargez la page.'));
        }
        try {
            return $this->wrap($action($survey->refresh(), $r));
        } catch (SurveyException $e) {
            return $this->fail($e);
        } catch (PDOException $e) {
            return $this->busy($e);
        }
    }

    /** Base momentanément saturée (verrou d'écriture SQLite non obtenu dans le délai) : 503 + « réessayez », jamais une erreur 500 ni une réponse perdue. */
    private function busy(PDOException $e): JsonResponse
    {
        if (! str_contains($e->getMessage(), 'database is locked') && ! str_contains($e->getMessage(), 'database table is locked')) {
            throw $e;
        }
        report($e);

        return $this->wrap(response()->json(['reason' => 'occupe', 'message' => 'Le serveur est très sollicité : nouvel essai dans un instant.'], 503)->header('Retry-After', '2'));
    }

    private function fail(SurveyException $e): JsonResponse
    {
        return $this->wrap(response()->json(['reason' => $e->reason, 'message' => $e->getMessage()] + $e->extra, $e->status));
    }

    /** Jamais mis en cache ; `Connection: close` sur le relevé : une connexion Apache n'est pas gardée ouverte par téléphone entre deux relevés. */
    private function wrap($response, ?int $poll = null)
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        if ($poll !== null) {
            $response->headers->set('X-Poll', (string) $poll);
            $response->headers->set('Connection', 'close');
        }

        return $response;
    }
}
