<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** La réponse d'un appareil à une question (unique par couple question/appareil) ; ses valeurs sont dans survey_response_values. */
class SurveyResponse extends Model
{
    protected $fillable = ['item_id', 'respondent_id', 'hidden'];

    protected $casts = ['hidden' => 'boolean'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(SurveyItem::class, 'item_id');
    }

    public function respondent(): BelongsTo
    {
        return $this->belongsTo(SurveyRespondent::class, 'respondent_id');
    }

    public function values(): HasMany
    {
        return $this->hasMany(SurveyResponseValue::class, 'response_id');
    }
}
