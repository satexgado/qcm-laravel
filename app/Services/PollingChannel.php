<?php

namespace App\Services;

use App\Models\QaQuestion;
use App\Models\Survey;
use App\Models\SurveyItem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Interrogation courte avec état versionné.
 *  - `state_rev` (en base) n'avance que par les actions de l'animateur : rares, donc sûres même en cache fichier.
 *  - Le reste (compteurs, votes) est dans une empreinte du contenu ; l'état est recalculé au plus une fois par seconde (verrou) :
 *    200 téléphones qui interrogent en même temps ne déclenchent qu'un calcul.
 *  - Un téléphone qui a déjà la bonne version reçoit 204, sans rien lire d'autre en base.
 */
class PollingChannel implements LiveChannel
{
    public const TTL = 1.0;

    /** [effectif maximal, secondes question ouverte, secondes en attente] : le serveur allonge l'intervalle quand il y a du monde. */
    public const STEPS = [[60, 3, 6], [150, 5, 8], [PHP_INT_MAX, 6, 10]];

    private function key(Survey $s): string
    {
        return 'survey:'.$s->id.':snap';
    }

    public function snapshot(Survey $s): array
    {
        $key = $this->key($s);
        $cached = Cache::get($key);
        if ($this->usable($cached, $s) && $cached['at'] >= microtime(true) - self::TTL) {
            return $cached;
        }
        $lock = Cache::lock($key.':lock', 5);
        if ($lock->get()) {
            try {
                $snap = $this->build($s);
                Cache::put($key, $snap, 60);

                return $snap;
            } finally {
                $lock->release();
            }
        }

        // Un autre processus recalcule : on sert la copie précédente tant que l'animateur n'a rien changé depuis.
        return $this->usable($cached, $s) ? $cached : $this->build($s);
    }

    private function usable(mixed $c, Survey $s): bool
    {
        return is_array($c) && ($c['rev'] ?? null) === (int) $s->state_rev;
    }

    public function hostChanged(Survey $s): void
    {
        Survey::whereKey($s->id)->increment('state_rev');
        $s->refresh();
        Cache::forget($this->key($s));
    }

    public function pollSeconds(Survey $s, int $participants): int
    {
        $waiting = ! ($s->isDirect() && $s->current_item_id && $s->currentItem?->status === SurveyItem::OPEN);
        if (! $s->isDirect()) {
            return 30;   // questionnaire : seul un changement de statut compte
        }
        foreach (self::STEPS as [$max, $open, $wait]) {
            if ($participants <= $max) {
                return $waiting ? $wait : $open;
            }
        }

        return 10;
    }

    private function build(Survey $s): array
    {
        $s->loadMissing('currentItem');
        // Brouillon : le code peut déjà circuler (il est affiché dans l'éditeur), mais rien du contenu n'est lisible avant l'ouverture.
        $draft = $s->status === Survey::DRAFT;
        $items = match (true) {
            $draft => collect(),
            $s->isDirect() => $s->current_item_id ? $s->items()->with('options')->whereKey($s->current_item_id)->get() : collect(),
            default => $s->items()->with('options')->get(),
        };

        $results = [];
        if ($s->isDirect()) {
            $results = SurveyResults::forItems($items->where('results_shown', true));
        }

        $qa = [];
        if ($s->qa_enabled && ! $draft) {
            $qa = QaQuestion::where('survey_id', $s->id)->whereIn('status', [QaQuestion::PUBLISHED, QaQuestion::ANSWERED])
                ->orderByRaw("status = 'repondue'")->orderByDesc('votes_count')->orderBy('id')->limit(100)->get()
                ->map(fn ($q) => ['id' => $q->id, 'text' => $q->text, 'author' => $q->author_name, 'votes' => $q->votes_count, 'answered' => $q->status === QaQuestion::ANSWERED, 'on_screen' => $q->on_screen])->all();
        }

        $data = [
            'survey' => [
                'code' => $s->join_code, 'title' => $s->title, 'description' => $s->description, 'mode' => $s->mode, 'status' => $s->status,
                'anonymity' => $s->anonymity, 'qa_enabled' => $s->qa_enabled, 'qa_locked' => $s->qa_locked, 'results_policy' => $s->results_policy,
            ],
            'current' => $s->current_item_id,
            'items' => $items->map(fn ($i) => self::publicItem($i))->values()->all(),
            'results' => $results,
            'qa' => $qa,
        ];
        $count = (int) DB::table('survey_respondents')->where('survey_id', $s->id)->count();

        return [
            'rev' => (int) $s->state_rev,
            'version' => $s->state_rev.'.'.substr(md5(json_encode($data)), 0, 10),   // le nombre de participants n'en fait pas partie : les arrivées ne forcent pas de rechargement
            'at' => microtime(true),
            'data' => $data,
            'count' => $count,
        ];
    }

    /** Ce que le téléphone a le droit de savoir d'une question : jamais d'identifiant interne autre que ceux des choix. */
    public static function publicItem(SurveyItem $i): array
    {
        $c = $i->config ?? [];

        return [
            'id' => $i->id, 'type' => $i->type, 'text' => $i->text, 'help' => $i->help, 'required' => $i->required, 'status' => $i->status,
            'results_shown' => $i->results_shown,
            'max_choices' => $i->type === SurveyItem::MULTIPLE ? ($c['max_choices'] ?? null) : null,
            'low_label' => $c['low_label'] ?? null, 'high_label' => $c['high_label'] ?? null,
            'options' => $i->options->map(fn ($o) => ['id' => $o->id, 'label' => $o->label])->values()->all(),
        ];
    }
}
