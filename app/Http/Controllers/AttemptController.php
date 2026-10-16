<?php

namespace App\Http\Controllers;

use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Services\AttemptService;
use App\Services\AttemptReport;
use App\Services\ResultPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttemptController extends Controller
{
    public function __construct(private AttemptService $service)
    {
    }

    /**
     * Le jeton de tentative (ULID, 128 bits, impossible à deviner) fait office d'accès : il fonctionne sans session,
     * depuis n'importe quel appareil (reprise avec le code), et ne dépend plus d'un cookie qui peut expirer ou être vidé.
     */
    private function find(string $token): Attempt
    {
        return $this->service->closeIfExpired(Attempt::where('token', $token)->with('participant')->firstOrFail());
    }

    private const OPS_RULES = [
        'ops' => ['present', 'array', 'max:200'],
        'ops.*.q' => ['required', 'integer'],
        'ops.*.opts' => ['sometimes', 'array', 'max:10'],
        'ops.*.opts.*' => ['integer'],
        'ops.*.flag' => ['sometimes', 'boolean'],
        'ops.*.ts' => ['required', 'integer'],
        'pos' => ['nullable', 'integer', 'min:0', 'max:500'],
        // Journal des sorties de la page (voir resources/js/events.js)
        'events' => ['sometimes', 'array', 'max:50'],
        'events.*.k' => ['required', 'in:leave,return'],
        'events.*.ts' => ['required', 'integer'],
        'events.*.src' => ['nullable', 'string', 'max:12'],
    ];
    public function show(string $token)
    {
        $attempt = $this->find($token);
        if (! $attempt->isOpen()) {
            return redirect()->route('attempt.result', $token);
        }

        \App\Services\LiveBoard::touch($attempt->id);
        $items = $attempt->items()->with(['question.theme', 'question.options', 'answers'])->get();

        $questions = $items->map(function (AttemptQuestion $it) {
            $opts = $it->question->options->keyBy('id');

            return [
                'id' => $it->question_id,
                'type' => $it->question->type,
                'theme' => $it->question->theme->name,
                'typeLabel' => $it->question->type === 'm' ? 'Choix multiples' : ($it->question->type === 'v' ? 'Vrai ou faux' : 'Choix unique'),
                'text' => $it->question->text,
                // Jamais is_correct côté client.
                'options' => collect($it->option_order)->map(fn ($id) => ['id' => $id, 'label' => $opts[$id]->label])->all(),
            ];
        })->values();

        $config = [
            'questions' => $questions,
            'answers' => $items->filter(fn ($i) => $i->answers->isNotEmpty())
                ->mapWithKeys(fn ($i) => [$i->question_id => $i->answers->pluck('question_option_id')->all()])->all() ?: new \stdClass,
            'flags' => $items->filter->flagged->mapWithKeys(fn ($i) => [$i->question_id => true])->all() ?: new \stdClass,
            'cur' => $attempt->current_index,
            'deadline' => $attempt->deadline_at->getTimestampMs(),
            'serverNow' => now()->getTimestampMs(),
            'track' => \App\Models\Setting::trackLeaves(),
            'token' => $token,
            'urls' => [
                'sync' => route('attempt.sync', $token),
                'submit' => route('attempt.submit', $token),
                'result' => route('attempt.result', $token),
            ],
        ];

        return view('participant.quiz', ['attempt' => $attempt, 'config' => $config]);
    }

    /** Enregistre un lot de modifications (peut être vide : battement de cœur) et renvoie l'état complet du serveur. */
    public function sync(Request $request, string $token): JsonResponse
    {
        $attempt = $this->find($token);
        if (! $attempt->isOpen()) {
            return $this->closed($token);
        }
        \App\Services\LiveBoard::touch($attempt->id);   // « dernière vue » (cache fichier, aucune écriture en base)
        $data = $request->validate(self::OPS_RULES);
        $r = $this->service->sync($attempt, $data['ops'], $data['pos'] ?? null, $data['events'] ?? []);
        if ($r['closed']) {
            return $this->closed($token);
        }

        // Battement de cœur (rien d'écrit) : l'instance vient d'être lue, inutile de la relire.
        $fresh = $data['ops'] || ! empty($data['events']) || (isset($data['pos']) && $data['pos'] !== $attempt->current_index);

        return response()->json($this->service->state($attempt, $fresh) + ['applied' => $r['applied'], 'ignored' => $r['ignored'], 'rejected' => $r['rejected']]);
    }

    /** Valide la tentative ; les dernières modifications en attente sur l'appareil (« ops ») sont appliquées d'abord. */
    public function submit(Request $request, string $token): JsonResponse
    {
        $attempt = $this->find($token);
        if ($attempt->isOpen()) {
            $data = $request->validate(['ops' => ['sometimes', 'array', 'max:200']] + array_diff_key(self::OPS_RULES, ['ops' => 1, 'pos' => 1]));
            // Le mode « auto » n'est retenu que si l'échéance est réellement dépassée (voir AttemptService::submit).
            $this->service->submit($attempt, 'manuel', $data['ops'] ?? [], $data['events'] ?? []);
        }

        return response()->json(['status' => Attempt::DONE, 'result_url' => route('attempt.result', $token)]);
    }

    private function closed(string $token): JsonResponse
    {
        return response()->json(['status' => Attempt::DONE, 'result_url' => route('attempt.result', $token)], 409);
    }
    /** Statut seul d'une tentative (token uniquement) : sert à la page de résultat pour détecter une réouverture par le formateur. */
    public function status(string $token): JsonResponse
    {
        return response()->json(['status' => $this->find($token)->status])->header('Cache-Control', 'no-store');
    }

    public function result(string $token)
    {
        $attempt = $this->find($token);
        if ($attempt->isOpen()) {
            return redirect()->route('attempt.show', $token);
        }

        // Ce que le candidat voit dépend du réglage de son type de test (côté serveur : rien n'est envoyé s'il est restreint).
        $review = $attempt->type->review();
        $items = AttemptReport::items($attempt);

        return view('participant.result', [
            'attempt' => $attempt, 'review' => $review,
            'themes' => $review === 'score' ? [] : AttemptReport::themes($items),
            'items' => $review === 'full' ? $items : collect(),
        ]);
    }

    public function pdf(string $token, ResultPdf $pdf)
    {
        $attempt = $this->find($token);
        abort_if($attempt->isOpen(), 404);

        return $pdf->download($attempt, $attempt->type->review());
    }
}
