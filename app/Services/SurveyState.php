<?php

namespace App\Services;

use App\Models\QaVote;
use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;

/**
 * Ce qu'un téléphone reçoit : l'état PUBLIC du sondage (partagé, mis en cache une seconde) + la partie PERSONNELLE de cet appareil
 * (ses propres réponses et votes). Rien d'un autre appareil n'en fait partie : pas de nom, pas de texte libre, uniquement des totaux.
 */
class SurveyState
{
    public function __construct(private LiveChannel $live)
    {
    }

    /** @return array{0: ?array<string, mixed>, 1: int} état complet (null = inchangé, 204) et secondes avant le prochain relevé */
    public function for(Survey $s, ?SurveyRespondent $r, ?string $clientVersion): array
    {
        $snap = $this->live->snapshot($s);
        $poll = $this->live->pollSeconds($s, $snap['count']);

        if ($clientVersion !== null && $clientVersion === $snap['version'] && $r) {
            return [null, $poll];
        }

        $data = $snap['data'];
        $visible = array_column($data['items'], 'id');
        $mine = ['joined' => (bool) $r, 'completed' => (bool) $r?->completed_at, 'name' => $r?->displayName(), 'answers' => (object) [], 'voted' => []];
        $results = $data['results'];

        if ($r) {
            $answers = [];
            if ($visible) {
                $rows = SurveyResponse::where('respondent_id', $r->id)->whereIn('item_id', $visible)->with('values')->get();
                foreach ($rows as $resp) {
                    $answers[$resp->item_id] = [
                        'options' => $resp->values->pluck('option_id')->filter()->values()->all(),
                        'number' => $resp->values->firstWhere('number', '!==', null)?->number,
                        'text' => $resp->values->first()?->text_key === null ? $resp->values->first()?->text : null,
                        'words' => $resp->values->whereNotNull('text_key')->pluck('text')->values()->all(),
                    ];
                }
            }
            $mine['answers'] = (object) $answers;
            $qaIds = array_column($data['qa'], 'id');
            $mine['voted'] = $qaIds ? QaVote::where('respondent_id', $r->id)->whereIn('qa_question_id', $qaIds)->pluck('qa_question_id')->all() : [];

            // Questionnaire : résultats visibles selon le réglage (à la fermeture, ou après avoir terminé), jamais de texte libre.
            if (! $s->isDirect() && $this->resultsAllowed($s, $r)) {
                $results = SurveyResults::forItems($s->items()->with('options')->get());
            }
        }

        return [array_merge(['version' => $snap['version']], $data, ['results' => $results, 'mine' => $mine]), $poll];
    }

    private function resultsAllowed(Survey $s, SurveyRespondent $r): bool
    {
        return match ($s->results_policy) {
            Survey::RESULTS_AFTER_ANSWER => (bool) $r->completed_at,
            Survey::RESULTS_HOST => $s->status === Survey::CLOSED,
            default => false,
        };
    }

    /** Question à l'écran pour la projection (publique côté formateur uniquement). */
    public static function currentItem(Survey $s): ?SurveyItem
    {
        return $s->current_item_id ? $s->items()->with('options')->whereKey($s->current_item_id)->first() : null;
    }
}
