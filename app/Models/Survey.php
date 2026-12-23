<?php

namespace App\Models;

use App\Services\SurveyCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Survey extends Model
{
    public const MODE_QUESTIONNAIRE = 'questionnaire';
    public const MODE_DIRECT = 'direct';

    public const DRAFT = 'brouillon';
    public const OPEN = 'ouvert';
    public const CLOSED = 'ferme';

    public const ANON = 'anonyme';
    public const FIRST_NAME = 'prenom';
    public const FULL_NAME = 'nom';

    public const RESULTS_HOST = 'animateur';
    public const RESULTS_AFTER_ANSWER = 'apres_reponse';
    public const RESULTS_NEVER = 'jamais';

    public const QA_DIRECT = 'directe';
    public const QA_PRE = 'pre';

    public const MODES = [self::MODE_QUESTIONNAIRE, self::MODE_DIRECT];
    public const STATUSES = [self::DRAFT, self::OPEN, self::CLOSED];
    public const ANONYMITIES = [self::ANON, self::FIRST_NAME, self::FULL_NAME];
    public const RESULTS_POLICIES = [self::RESULTS_HOST, self::RESULTS_AFTER_ANSWER, self::RESULTS_NEVER];

    protected $fillable = [
        'title', 'description', 'join_code', 'mode', 'status', 'anonymity', 'results_policy', 'qa_enabled', 'qa_moderation', 'qa_locked', 'device_limit',
        'current_item_id', 'opened_at', 'closed_at', 'archived_at',
    ];

    protected $casts = [
        'qa_enabled' => 'boolean', 'device_limit' => 'boolean',
        'qa_locked' => 'boolean',
        'state_rev' => 'integer',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (Survey $s) {
            $s->join_code ??= SurveyCode::generate();
        });
    }

    public function items(): HasMany
    {
        return $this->hasMany(SurveyItem::class)->orderBy('position');
    }

    public function respondents(): HasMany
    {
        return $this->hasMany(SurveyRespondent::class);
    }

    public function qaQuestions(): HasMany
    {
        return $this->hasMany(QaQuestion::class);
    }

    public function currentItem(): BelongsTo
    {
        return $this->belongsTo(SurveyItem::class, 'current_item_id');
    }

    public function modeLabel(): string
    {
        return $this->isDirect() ? 'Session en direct' : 'Questionnaire';
    }

    public function statusLabel(): string
    {
        return match ($this->status) { self::OPEN => 'Ouvert', self::CLOSED => 'Fermé', default => 'Brouillon' };
    }

    public function isDirect(): bool
    {
        return $this->mode === self::MODE_DIRECT;
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN && $this->archived_at === null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function scopeNotArchived($q)
    {
        return $q->whereNull('archived_at');
    }
}
