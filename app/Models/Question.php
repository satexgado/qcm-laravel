<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Question extends Model
{
    public const TYPE_LABELS = ['u' => 'Choix unique', 'm' => 'Choix multiples', 'v' => 'Vrai / Faux'];

    protected $fillable = ['code', 'theme_id', 'type', 'text', 'explanation', 'source', 'is_active', 'archived_at'];

    protected $casts = ['is_active' => 'boolean', 'archived_at' => 'datetime'];

    protected static function booted(): void
    {
        $forget = fn () => \Illuminate\Support\Facades\Cache::forget(\App\Services\QuestionPicker::CACHE_KEY);
        static::saved($forget);
        static::deleted($forget);
    }

    /** Archivée = retirée de la banque et du tirage, historique des candidats conservé. */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function scopeNotArchived($q)
    {
        return $q->whereNull('archived_at');
    }

    public function theme(): BelongsTo
    {
        return $this->belongsTo(Theme::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('position');
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPE_LABELS[$this->type] ?? '';
    }
}
