<?php

namespace App\Models;

use App\Enums\TestType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Participant extends Model
{
    protected $fillable = ['key', 'nom', 'prenom'];

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class);
    }

    public function retryAuthorizations(): HasMany
    {
        return $this->hasMany(RetryAuthorization::class);
    }

    public function hasRetryAuthorization(TestType $type): bool
    {
        return $this->retryAuthorizations()->where('type', $type->value)->exists();
    }

    public function authorizeRetry(TestType $type): void
    {
        $this->retryAuthorizations()->firstOrCreate(['type' => $type->value]);
    }

    /** Une évaluation déjà terminée bloque le même type tant que le formateur n'a pas autorisé une nouvelle tentative. L'entraînement n'est jamais bloqué. */
    public function isBlockedFor(TestType $type): bool
    {
        return ! $type->isTraining()
            && $this->attempts()->where('type', $type->value)->where('status', Attempt::DONE)->exists()
            && ! $this->hasRetryAuthorization($type);
    }
}
