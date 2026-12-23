<?php

namespace Tests\Feature;

use App\Models\Survey;
use App\Models\SurveyItem;
use App\Services\BackupService;

/** Aides communes aux tests du module Sondages. */
abstract class SurveyTestCase extends QcmTestCase
{
    /** Évite de créer de vraies sauvegardes dans storage/ : enregistre seulement les raisons demandées. */
    protected object $backupSpy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupSpy = new class extends BackupService {
            public array $reasons = [];

            public function create(string $reason = 'manuelle'): ?array
            {
                $this->reasons[] = $reason;

                return [];
            }
        };
        $this->app->instance(BackupService::class, $this->backupSpy);
    }

    /** Sondage de démonstration : 1 choix unique, 2 choix multiple (2 max), 3 échelle, 4 texte, 5 nuage. */
    protected function makeSurvey(array $over = [], ?array $items = null): Survey
    {
        $s = Survey::create($over + ['title' => 'Sondage test', 'status' => Survey::OPEN, 'opened_at' => now()]);
        $items ??= [
            ['type' => SurveyItem::SINGLE, 'text' => 'Rythme ?', 'options' => ['Lent', 'Bon', 'Rapide']],
            ['type' => SurveyItem::MULTIPLE, 'text' => 'Sujets utiles ?', 'options' => ['Réseau', 'Sécurité', 'Données'], 'config' => ['max_choices' => 2]],
            ['type' => SurveyItem::SCALE, 'text' => 'Satisfaction ?', 'config' => ['low_label' => 'Bof', 'high_label' => 'Top']],
            ['type' => SurveyItem::TEXT, 'text' => 'Commentaire ?'],
            ['type' => SurveyItem::WORDS, 'text' => 'Un mot ?'],
        ];
        foreach (array_values($items) as $i => $d) {
            $item = SurveyItem::create(['survey_id' => $s->id, 'position' => $i, 'type' => $d['type'], 'text' => $d['text'], 'required' => $d['required'] ?? false, 'config' => $d['config'] ?? null]);
            foreach (array_values($d['options'] ?? []) as $k => $label) {
                $item->options()->create(['position' => $k, 'label' => $label]);
            }
        }

        return $s->load('items.options');
    }

    protected function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
    }

    /** Client « téléphone » : jeton d'appareil dans l'en-tête, réponses JSON. */
    protected function phone(string $token)
    {
        return $this->withHeaders(['X-Device' => $token, 'Accept' => 'application/json']);
    }

    protected function joinAs(Survey $s, ?string $token = null, array $body = []): string
    {
        $token ??= $this->token();
        $this->phone($token)->postJson("/s/{$s->join_code}/join", $body)->assertOk();

        return $token;
    }

    protected function answerAs(Survey $s, string $token, int $itemId, array $payload)
    {
        return $this->phone($token)->putJson("/s/{$s->join_code}/reponse", ['item_id' => $itemId] + $payload);
    }

    protected function stateAs(Survey $s, ?string $token, ?string $version = null)
    {
        return $this->phone($token ?? $this->token())->getJson("/s/{$s->join_code}/etat".($version ? '?v='.urlencode($version) : ''));
    }

    protected function item(Survey $s, int $position): SurveyItem
    {
        return $s->items()->with('options')->where('position', $position)->firstOrFail();
    }
}
