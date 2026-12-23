<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SurveyItem extends Model
{
    public const SINGLE = 'choix_unique';
    public const MULTIPLE = 'choix_multiple';
    public const SCALE = 'echelle';
    public const TEXT = 'texte';
    public const WORDS = 'nuage';

    public const WAITING = 'attente';
    public const OPEN = 'ouverte';
    public const CLOSED = 'fermee';

    public const TYPES = [self::SINGLE, self::MULTIPLE, self::SCALE, self::TEXT, self::WORDS];
    public const STATUSES = [self::WAITING, self::OPEN, self::CLOSED];

    /** Valeurs de l'échelle (fixe : 1 à 5). */
    public const SCALE_MIN = 1;
    public const SCALE_MAX = 5;

    public const TEXT_MAX = 280;
    public const WORDS_MAX = 3;

    protected $fillable = ['survey_id', 'position', 'type', 'text', 'help', 'required', 'config', 'status', 'results_shown', 'opened_at', 'closed_at'];

    protected $casts = [
        'required' => 'boolean',
        'results_shown' => 'boolean',
        'config' => 'array',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(SurveyItemOption::class, 'item_id')->orderBy('position');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class, 'item_id');
    }

    public function hasChoices(): bool
    {
        return in_array($this->type, [self::SINGLE, self::MULTIPLE], true);
    }

    /** Nombre maximal de choix pour une question à choix multiple (null = pas de limite). */
    public function maxChoices(): ?int
    {
        return $this->type === self::MULTIPLE ? ($this->config['max_choices'] ?? null) : 1;
    }
}
