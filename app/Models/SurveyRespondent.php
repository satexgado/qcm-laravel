<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un appareil participant à un sondage. Le jeton n'est JAMAIS stocké : seule son empreinte SHA-256 l'est. */
class SurveyRespondent extends Model
{
    /** Jeton fabriqué par le téléphone (aléatoire, base64url) : forme acceptée avant tout accès à la base. */
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22,64}$/';

    protected $fillable = ['survey_id', 'device_hash', 'ip_hash', 'first_name', 'last_name', 'completed_at'];

    protected $hidden = ['device_hash'];

    protected $casts = ['completed_at' => 'datetime'];

    public static function isValidToken(?string $token): bool
    {
        return is_string($token) && preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Retrouve l'appareil d'un sondage à partir de son jeton (null si le jeton est mal formé ou inconnu). */
    public static function findByToken(int $surveyId, ?string $token): ?self
    {
        if (! self::isValidToken($token)) {
            return null;
        }

        return self::where('survey_id', $surveyId)->where('device_hash', self::hashToken($token))->first();
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SurveyResponse::class, 'respondent_id');
    }

    /** Nom affiché selon l'anonymat du sondage : null si anonyme. */
    public function displayName(): ?string
    {
        $name = trim(($this->first_name ?? '').' '.($this->last_name ?? ''));

        return $name === '' ? null : $name;
    }
}
