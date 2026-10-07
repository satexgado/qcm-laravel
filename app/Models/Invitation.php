<?php

namespace App\Models;

use App\Enums\TestType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Convocation à une évaluation : un candidat + un type de test + un code personnel à usage unique. */
class Invitation extends Model
{
    public const PENDING = 'en_attente';
    public const IN_PROGRESS = 'en_cours';
    public const USED = 'utilisee';
    public const REVOKED = 'annulee';

    public const STATUS_LABELS = [
        self::PENDING => 'En attente', self::IN_PROGRESS => 'En cours', self::USED => 'Utilisée', self::REVOKED => 'Annulée',
    ];

    protected $fillable = ['code', 'participant_id', 'type', 'created_by', 'revoked_at'];

    protected $casts = ['type' => TestType::class, 'revoked_at' => 'datetime'];

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function attempt(): HasOne
    {
        return $this->hasOne(Attempt::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Statut calculé (jamais stocké) : annulée > utilisée > en cours > en attente. */
    public function status(): string
    {
        if ($this->revoked_at) {
            return self::REVOKED;
        }
        $attempt = $this->relationLoaded('attempt') ? $this->attempt : $this->attempt()->first();
        if (! $attempt) {
            return self::PENDING;
        }

        return $attempt->isDone() ? self::USED : self::IN_PROGRESS;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status()];
    }

    public function isPending(): bool
    {
        return $this->status() === self::PENDING;
    }
}
