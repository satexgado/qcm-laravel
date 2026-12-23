<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyRespondent;
use App\Models\SurveyResponse;
use App\Models\SurveyResponseValue;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Côté participant : rejoindre un sondage, répondre, terminer. Tout est idempotent (renvoyer deux fois la même réponse = une réponse)
 * et vérifié côté serveur : le client n'est jamais cru sur les choix valides, l'ouverture de la question ou le nombre de choix.
 */
class SurveyAnswers
{
    public function join(Survey $s, string $token, ?string $first, ?string $last, ?string $ip = null): SurveyRespondent
    {
        if (! SurveyRespondent::isValidToken($token)) {
            throw new SurveyException('jeton', 422, 'Appareil non reconnu : rechargez la page.');
        }
        if (! $s->isOpen()) {
            throw new SurveyException('ferme', 409, "Ce sondage n'est pas ouvert.");
        }
        [$first, $last] = $this->names($s, $first, $last);
        $hash = SurveyRespondent::hashToken($token);
        $r = SurveyRespondent::where('survey_id', $s->id)->where('device_hash', $hash)->first();

        if (! $r) {
            if ($s->anonymity === Survey::FULL_NAME && ($first === null || $last === null)) {
                throw new SurveyException('nom', 422, 'Indiquez votre prénom et votre nom pour participer.');
            }
            $ipHash = $ip === null ? null : hash_hmac('sha256', $s->id.'|'.$ip, (string) config('app.key'));
            try {
                // Compter puis créer dans la même transaction : des arrivées simultanées ne dépassent pas la limite.
                $r = DB::transaction(function () use ($s, $hash, $first, $last, $ip, $ipHash) {
                    $this->checkDeviceLimit($s, $ip, $ipHash);

                    return SurveyRespondent::create(['survey_id' => $s->id, 'device_hash' => $hash, 'ip_hash' => $ipHash, 'first_name' => $first, 'last_name' => $last]);
                });
            } catch (QueryException) {   // deux envois simultanés du même appareil : l'autre a gagné
                $r = SurveyRespondent::where('survey_id', $s->id)->where('device_hash', $hash)->firstOrFail();
            }
        } elseif ($s->anonymity !== Survey::ANON && ($first !== null || $last !== null)) {
            $r->update(['first_name' => $first ?? $r->first_name, 'last_name' => $last ?? $r->last_name]);
        }

        return $r;
    }

    private function checkDeviceLimit(Survey $s, ?string $ip, ?string $ipHash): void
    {
        $max = (int) config('qcm.survey_max_per_ip');
        // Le PC serveur lui-même n'est pas limité (essais du formateur, poste partagé sur place).
        if (! $s->device_limit || $max <= 0 || $ip === null || in_array($ip, ['127.0.0.1', '::1'], true)) {
            return;
        }
        if (SurveyRespondent::where('survey_id', $s->id)->where('ip_hash', $ipHash)->count() >= $max) {
            throw new SurveyException('limite', 403, 'Nombre maximal de participations atteint pour cet appareil. Si ce n\'est pas le cas, prévenez l\'animateur.');
        }
    }

    /** @return array{0: ?string, 1: ?string} noms selon l'anonymat du sondage (anonyme : rien n'est conservé) */
    private function names(Survey $s, ?string $first, ?string $last): array
    {
        if ($s->anonymity === Survey::ANON) {
            return [null, null];
        }
        $f = SurveyText::clean($first, 80) ?: null;
        $l = $s->anonymity === Survey::FULL_NAME ? (SurveyText::clean($last, 80) ?: null) : null;

        return [$f, $l];
    }

    /** @param array<string, mixed> $p charge utile du client (options / number / text / words) */
    public function answer(Survey $s, SurveyRespondent $r, int $itemId, array $p): void
    {
        if (! $s->isOpen()) {
            throw new SurveyException('ferme', 409, "Ce sondage n'est pas ouvert.");
        }
        $item = SurveyItem::where('survey_id', $s->id)->with('options')->find($itemId);
        if (! $item) {
            throw new SurveyException('question', 404, 'Question inconnue.');
        }
        if ($s->isDirect() && ! ($s->current_item_id === $item->id && $item->status === SurveyItem::OPEN)) {
            throw new SurveyException('question_fermee', 409, "Cette question n'est plus ouverte.");
        }

        [$rows, $hidden] = $this->values($item, $p);

        DB::transaction(function () use ($item, $r, $rows, $hidden) {
            $resp = SurveyResponse::where('item_id', $item->id)->where('respondent_id', $r->id)->first();
            if ($rows === []) {
                $resp?->delete();   // réponse effacée par le participant (les valeurs partent en cascade)

                return;
            }
            if ($resp) {
                $resp->values()->delete();
                $resp->update(['hidden' => $hidden]);
                $resp->touch();
            } else {
                $resp = SurveyResponse::create(['item_id' => $item->id, 'respondent_id' => $r->id, 'hidden' => $hidden]);
            }
            foreach ($rows as $row) {
                SurveyResponseValue::create(['response_id' => $resp->id] + $row);
            }
        });
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool} valeurs à enregistrer ([] = effacer) et drapeau « masquée » */
    private function values(SurveyItem $item, array $p): array
    {
        switch ($item->type) {
            case SurveyItem::SINGLE:
            case SurveyItem::MULTIPLE:
                $ids = array_values(array_unique(array_map('intval', is_array($p['options'] ?? null) ? $p['options'] : [])));
                $valid = $item->options->pluck('id')->all();
                if (array_diff($ids, $valid)) {
                    throw new SurveyException('choix', 422, 'Choix inconnu.');
                }
                $max = $item->maxChoices();
                if ($max !== null && count($ids) > $max) {
                    throw new SurveyException('trop_de_choix', 422, $max === 1 ? 'Un seul choix est possible.' : "Au plus {$max} choix.", ['max' => $max]);
                }

                return [array_map(fn ($id) => ['option_id' => $id], $ids), false];

            case SurveyItem::SCALE:
                if (! isset($p['number']) || $p['number'] === null || $p['number'] === '') {
                    return [[], false];
                }
                $n = filter_var($p['number'], FILTER_VALIDATE_INT);
                if ($n === false || $n < SurveyItem::SCALE_MIN || $n > SurveyItem::SCALE_MAX) {
                    throw new SurveyException('valeur', 422, 'Note entre '.SurveyItem::SCALE_MIN.' et '.SurveyItem::SCALE_MAX.'.');
                }

                return [[['number' => $n]], false];

            case SurveyItem::TEXT:
                $t = SurveyText::clean(is_string($p['text'] ?? null) ? $p['text'] : '', SurveyItem::TEXT_MAX);

                return $t === '' ? [[], false] : [[['text' => $t]], SurveyText::containsBanned($t)];

            case SurveyItem::WORDS:
                $words = [];
                foreach (is_array($p['words'] ?? null) ? $p['words'] : [] as $w) {
                    $w = SurveyText::clean(is_string($w) ? $w : '', 40);
                    $key = SurveyResponseValue::textKey($w);
                    if ($w !== '' && $key !== '') {
                        $words[$key] ??= $w;   // le premier garde sa graphie (« École » avant « ecole »)
                    }
                }
                $words = array_slice($words, 0, SurveyItem::WORDS_MAX, true);
                $hidden = false;
                $rows = [];
                foreach ($words as $key => $w) {
                    $hidden = $hidden || SurveyText::containsBanned($w);
                    $rows[] = ['text' => $w, 'text_key' => $key];
                }

                return [$rows, $hidden];
        }

        throw new SurveyException('type', 422, 'Type de question inconnu.');
    }

    /** Termine le questionnaire : refuse s'il reste une question obligatoire sans réponse. */
    public function complete(Survey $s, SurveyRespondent $r): void
    {
        if (! $s->isOpen()) {
            throw new SurveyException('ferme', 409, "Ce sondage n'est pas ouvert.");
        }
        $answered = SurveyResponse::where('respondent_id', $r->id)->pluck('item_id')->all();
        $missing = $s->items()->where('required', true)->whereNotIn('id', $answered)->pluck('id')->all();
        if ($missing) {
            throw new SurveyException('obligatoires', 422, 'Répondez aux questions obligatoires.', ['missing' => $missing]);
        }
        $r->update(['completed_at' => $r->completed_at ?? now()]);
    }
}
