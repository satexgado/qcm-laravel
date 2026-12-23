<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurveyItemOption extends Model
{
    public $timestamps = false;

    protected $fillable = ['item_id', 'position', 'label'];

    public function item(): BelongsTo
    {
        return $this->belongsTo(SurveyItem::class, 'item_id');
    }
}
