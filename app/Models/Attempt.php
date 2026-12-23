<?php

namespace App\Models;

use App\Enums\TestType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Attempt extends Model
{
    public const OPEN = 'en_cours';
    public const DONE = 'termine';

    protected $fillable = [
        'token', 'participant_id', 'invitation_id', 'type', 'number', 'started_at', 'deadline_at', 'ended_at', 'status', 'submit_mode',
        'limit_min', 'current_index', 'late_sync_count', 'duration_sec', 'score', 'total', 'pct', 'threshold', 'admis', 'leave_count', 'away_seconds', 'extra_minutes',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'deadline_at' => 'datetime',
        'ended_at' => 'datetime',
        'admis' => 'boolean',
        'score' => 'float',
        'type' => TestType::class,
    ];

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(Invitation::class);
    }

    /** Attestation : évaluation terminée et réussie d'un candidat identifié (jamais un entraînement). */
    public function canHaveCertificate(): bool
    {
        return $this->isDone() && $this->admis && ! $this->type->isTraining() && $this->participant_id !== null;
    }

    /** Candidat (prénom nom) ou « Anonyme » pour un entraînement. */
    public function holderName(): string
    {
        return $this->participant?->fullName() ?: 'Anonyme';
    }

    public function items(): HasMany
    {
        return $this->hasMany(AttemptQuestion::class)->orderBy('position');
    }

    public function typeLabel(): string
    {
        return $this->type->label();
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isDone(): bool
    {
        return $this->status === self::DONE;
    }

    /** Échéance dépassée + délai de grâce écoulé : plus aucune réponse n'est acceptée, la tentative est clôturée. */
    public function isPastGrace(?int $graceSeconds = null): bool
    {
        return now()->greaterThanOrEqualTo($this->deadline_at->copy()->addSeconds($graceSeconds ?? Setting::graceSeconds()));
    }

    public function isExpired(): bool
    {
        return now()->greaterThanOrEqualTo($this->deadline_at);
    }

    public function modeLabel(): string
    {
        return match ($this->submit_mode) {
            'auto' => 'Automatique (fin du temps)', 'admin' => 'Terminée par le formateur', default => 'Manuelle',
        };
    }
}
