<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttemptQuestion extends Model
{
    public $timestamps = false;

    protected $fillable = ['attempt_id', 'question_id', 'position', 'option_order', 'flagged', 'is_correct', 'points', 'answer_ts', 'flag_ts'];

    protected $casts = ['option_order' => 'array', 'flagged' => 'boolean', 'is_correct' => 'boolean', 'points' => 'float'];

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(AttemptAnswer::class);
    }
}
