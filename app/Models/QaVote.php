<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QaVote extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['qa_question_id', 'respondent_id'];

    public function question(): BelongsTo
    {
        return $this->belongsTo(QaQuestion::class, 'qa_question_id');
    }

    public function respondent(): BelongsTo
    {
        return $this->belongsTo(SurveyRespondent::class, 'respondent_id');
    }
}
