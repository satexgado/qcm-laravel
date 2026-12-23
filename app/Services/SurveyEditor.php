<?php

namespace App\Services;

use App\Models\Survey;
use App\Models\SurveyItem;
use App\Models\SurveyResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Création et modification d'un sondage par le formateur.
 * Règle d'intégrité : dès qu'un sondage a reçu une réponse, on ne peut plus changer le type ni les choix d'une question existante
 * (cela fausserait les résultats) : seulement corriger son texte, réordonner et AJOUTER des questions. Mode et anonymat sont figés dès l'ouverture.
 */
class SurveyEditor
{
    public const MAX_ITEMS = 60;
    public const MAX_OPTIONS = 12;

    public static function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'mode' => ['sometimes', Rule::in(Survey::MODES)],
            'anonymity' => ['sometimes', Rule::in(Survey::ANONYMITIES)],
            'results_policy' => ['required', Rule::in(Survey::RESULTS_POLICIES)],
            'qa_enabled' => ['sometimes', 'boolean'],
            'device_limit' => ['sometimes', 'boolean'],
            'qa_moderation' => ['required', Rule::in([Survey::QA_DIRECT, Survey::QA_PRE])],
            'items' => ['nullable', 'array', 'max:'.self::MAX_ITEMS],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.type' => ['required', Rule::in(SurveyItem::TYPES)],
            'items.*.text' => ['required', 'string', 'max:500'],
            'items.*.help' => ['nullable', 'string', 'max:255'],
            'items.*.required' => ['sometimes', 'boolean'],
            'items.*.max_choices' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_OPTIONS],
            'items.*.low_label' => ['nullable', 'string', 'max:40'],
            'items.*.high_label' => ['nullable', 'string', 'max:40'],
            'items.*.options' => ['nullable', 'array', 'max:'.self::MAX_OPTIONS],
            'items.*.options.*' => ['nullable', 'string', 'max:200'],
        ];
    }

    public static function messages(): array
    {
        return [
            'title.required' => 'Donnez un titre au sondage.',
            'items.*.text.required' => "Chaque question doit avoir un énoncé.",
            'items.*.text.max' => "Un énoncé ne peut pas dépasser 500 caractères.",
            'items.max' => 'Un sondage ne peut pas contenir plus de '.self::MAX_ITEMS.' questions.',
            'items.*.options.max' => 'Une question ne peut pas avoir plus de '.self::MAX_OPTIONS.' choix.',
        ];
    }

    public static function hasResponses(Survey $s): bool
    {
        return $s->exists && SurveyResponse::whereIn('item_id', SurveyItem::where('survey_id', $s->id)->select('id'))->exists();
    }

    /** Nettoie les choix (vides retirés) et vérifie qu'une question à choix en a 2 au moins. */
    public static function normalizeItems(array $items): array
    {
        $out = [];
        $errors = [];
        foreach (array_values($items) as $i => $d) {
            $d['options'] = array_values(array_filter(array_map(fn ($o) => SurveyText::clean((string) $o, 200), $d['options'] ?? []), fn ($o) => $o !== ''));
            if (in_array($d['type'], [SurveyItem::SINGLE, SurveyItem::MULTIPLE], true)) {
                if (count($d['options']) < 2) {
                    $errors["items.$i.options"] = 'Question '.($i + 1).' : ajoutez au moins deux choix.';
                }
                if ($d['type'] === SurveyItem::MULTIPLE && ! empty($d['max_choices']) && (int) $d['max_choices'] > count($d['options'])) {
                    $d['max_choices'] = count($d['options']);
                }
            } else {
                $d['options'] = [];
            }
            $out[] = $d;
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $out;
    }

    public function save(Survey $s, array $data): Survey
    {
        $items = self::normalizeItems($data['items'] ?? []);

        return DB::transaction(function () use ($s, $data, $items) {
            $locked = self::hasResponses($s);
            $started = $s->exists && $s->opened_at !== null;

            $attrs = [
                'title' => SurveyText::clean($data['title'], 160),
                'description' => ($d = SurveyText::clean($data['description'] ?? '', 2000)) === '' ? null : $d,
                'results_policy' => $data['results_policy'],
                'qa_moderation' => $data['qa_moderation'],
            ];
            if (! $started) {
                $attrs['mode'] = $data['mode'] ?? Survey::MODE_QUESTIONNAIRE;
                $attrs['anonymity'] = $data['anonymity'] ?? Survey::ANON;
            }
            if (array_key_exists('device_limit', $data)) {
                $attrs['device_limit'] = (bool) $data['device_limit'];
            }
            $mode = $attrs['mode'] ?? $s->mode;
            $attrs['qa_enabled'] = $mode === Survey::MODE_DIRECT && ! empty($data['qa_enabled']);
            $s->fill($attrs)->save();

            $existing = $s->items()->get()->keyBy('id');
            $keep = [];
            $pos = 0;
            foreach ($items as $d) {
                $item = ! empty($d['id']) ? $existing->get((int) $d['id']) : null;
                if ($item) {
                    $fields = ['position' => $pos++, 'text' => SurveyText::clean($d['text'], 500), 'help' => ($h = SurveyText::clean($d['help'] ?? '', 255)) === '' ? null : $h];
                    if (! $locked) {
                        $fields += ['type' => $d['type'], 'required' => ! empty($d['required']), 'config' => self::config($d)];
                    }
                    $item->update($fields);
                    if (! $locked) {
                        $item->options()->delete();
                        $this->options($item, $d['options']);
                    }
                    $keep[] = $item->id;
                } else {
                    $item = $s->items()->create([
                        'position' => $pos++, 'type' => $d['type'], 'text' => SurveyText::clean($d['text'], 500),
                        'help' => ($h = SurveyText::clean($d['help'] ?? '', 255)) === '' ? null : $h,
                        'required' => ! empty($d['required']), 'config' => self::config($d),
                    ]);
                    $this->options($item, $d['options']);
                    $keep[] = $item->id;
                }
            }
            // Questions absentes de l'envoi : supprimées si aucune réponse n'existe ; sinon conservées (placées à la suite).
            foreach ($existing as $id => $item) {
                if (in_array($id, $keep, true)) {
                    continue;
                }
                $locked ? $item->update(['position' => $pos++]) : $item->delete();
            }
            if ($s->current_item_id && ! SurveyItem::whereKey($s->current_item_id)->exists()) {
                $s->update(['current_item_id' => null]);
            }

            return $s;
        });
    }

    private function options(SurveyItem $item, array $labels): void
    {
        foreach ($labels as $i => $label) {
            $item->options()->create(['position' => $i, 'label' => $label]);
        }
    }

    private static function config(array $d): ?array
    {
        $c = match ($d['type']) {
            SurveyItem::MULTIPLE => ['max_choices' => ! empty($d['max_choices']) ? (int) $d['max_choices'] : null],
            SurveyItem::SCALE => ['low_label' => SurveyText::clean($d['low_label'] ?? '', 40) ?: null, 'high_label' => SurveyText::clean($d['high_label'] ?? '', 40) ?: null],
            default => [],
        };
        $c = array_filter($c, fn ($v) => $v !== null);

        return $c ?: null;
    }

    public function duplicate(Survey $s): Survey
    {
        return DB::transaction(function () use ($s) {
            $copy = Survey::create([
                'title' => Str::limit($s->title.' (copie)', 160, ''), 'description' => $s->description, 'mode' => $s->mode, 'anonymity' => $s->anonymity,
                'results_policy' => $s->results_policy, 'qa_enabled' => $s->qa_enabled, 'qa_moderation' => $s->qa_moderation, 'device_limit' => $s->device_limit,
            ]);
            foreach ($s->items()->with('options')->get() as $item) {
                $new = $copy->items()->create(['position' => $item->position, 'type' => $item->type, 'text' => $item->text, 'help' => $item->help, 'required' => $item->required, 'config' => $item->config]);
                foreach ($item->options as $o) {
                    $new->options()->create(['position' => $o->position, 'label' => $o->label]);
                }
            }

            return $copy;
        });
    }

    /** Un sondage ne peut être ouvert que s'il a au moins une question. */
    public static function canOpen(Survey $s): bool
    {
        return $s->items()->exists();
    }
}
