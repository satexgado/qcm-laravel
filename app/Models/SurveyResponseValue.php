<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class SurveyResponseValue extends Model
{
    public $timestamps = false;

    protected $fillable = ['response_id', 'option_id', 'number', 'text', 'text_key'];

    protected $casts = ['number' => 'integer'];

    /** Forme normalisée d'un mot ou d'un texte court (minuscules, sans accents, espaces réduits) pour regrouper le nuage de mots. */
    public static function textKey(string $text): string
    {
        return Str::limit(Str::lower(Str::ascii(trim(preg_replace('/\s+/u', ' ', $text)))), 120, '');
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(SurveyResponse::class, 'response_id');
    }

    public function option(): BelongsTo
    {
        return $this->belongsTo(SurveyItemOption::class, 'option_id');
    }
}
