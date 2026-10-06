<?php

namespace App\Http\Controllers;

use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Services\AttemptService;
use App\Services\ResultPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttemptController extends Controller
{
    public function __construct(private AttemptService $service)
    {
    }

    /** Une tentative n'est accessible que depuis la session qui l'a démarrée. */
    private function owned(Request $request, string $token): Attempt
    {
        abort_unless(in_array($token, (array) $request->session()->get('attempt_tokens', []), true), 404);

        return $this->service->closeIfExpired(Attempt::where('token', $token)->with('participant')->firstOrFail());
    }

    public function show(Request $request, string $token)
    {
        $attempt = $this->owned($request, $token);
        if (! $attempt->isOpen()) {
            return redirect()->route('attempt.result', $token);
        }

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
            'csrf' => csrf_token(),
            'urls' => [
                'answers' => route('attempt.answers', $token),
                'flag' => route('attempt.flag', $token),
                'position' => route('attempt.position', $token),
                'submit' => route('attempt.submit', $token),
                'result' => route('attempt.result', $token),
            ],
        ];

        return view('participant.quiz', ['attempt' => $attempt, 'config' => $config]);
    }

    public function answers(Request $request, string $token): JsonResponse
    {
        $attempt = $this->owned($request, $token);
        $data = $request->validate(['question_id' => ['required', 'integer'], 'option_ids' => ['present', 'array', 'max:10'], 'option_ids.*' => ['integer']]);

        if (! $this->service->answer($attempt, $data['question_id'], $data['option_ids'])) {
            return response()->json(['closed' => ! $attempt->isOpen()], $attempt->isOpen() ? 422 : 409);
        }

        return response()->json(['ok' => true]);
    }

    public function flag(Request $request, string $token): JsonResponse
    {
        $attempt = $this->owned($request, $token);
        if (! $attempt->isOpen()) {
            return response()->json(['closed' => true], 409);
        }
        $data = $request->validate(['question_id' => ['required', 'integer'], 'flagged' => ['required', 'boolean']]);
        $attempt->items()->where('question_id', $data['question_id'])->update(['flagged' => $data['flagged']]);

        return response()->json(['ok' => true]);
    }

    public function position(Request $request, string $token): JsonResponse
    {
        $attempt = $this->owned($request, $token);
        if (! $attempt->isOpen()) {
            return response()->json(['closed' => true], 409);
        }
        $data = $request->validate(['index' => ['required', 'integer', 'min:0', 'max:500']]);
        $attempt->update(['current_index' => $data['index']]);

        return response()->json(['ok' => true]);
    }

    public function submit(Request $request, string $token): JsonResponse
    {
        $attempt = $this->owned($request, $token);
        if ($attempt->isOpen()) {
            // Le mode « auto » n'est retenu que si l'échéance est réellement dépassée (voir AttemptService::submit).
            $this->service->submit($attempt, 'manuel');
        }

        return response()->json(['ok' => true]);
    }

    public function result(Request $request, string $token)
    {
        $attempt = $this->owned($request, $token);
        if ($attempt->isOpen()) {
            return redirect()->route('attempt.show', $token);
        }

        return view('participant.result', ['attempt' => $attempt]);
    }

    public function pdf(Request $request, string $token, ResultPdf $pdf)
    {
        $attempt = $this->owned($request, $token);
        abort_if($attempt->isOpen(), 404);

        return $pdf->download($attempt);
    }
}
