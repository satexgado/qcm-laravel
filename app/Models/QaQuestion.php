<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Question posée par le public pendant une session en direct. `votes_count` est tenu dans la même transaction que le vote. */
class QaQuestion extends Model
{
    public const PENDING = 'en_attente';
    public const PUBLISHED = 'publiee';
    public const HIDDEN = 'masquee';
    public const ANSWERED = 'repondue';

    public const STATUSES = [self::PENDING, self::PUBLISHED, self::HIDDEN, self::ANSWERED];

    public const TEXT_MAX = 500;

    protected $fillable = ['survey_id', 'respondent_id', 'author_name', 'text', 'status', 'on_screen', 'votes_count', 'answered_at'];

    protected $casts = [
        'on_screen' => 'boolean',
        'votes_count' => 'integer',
        'answered_at' => 'datetime',
    ];

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function respondent(): BelongsTo
    {
        return $this->belongsTo(SurveyRespondent::class, 'respondent_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(QaVote::class);
    }
}
