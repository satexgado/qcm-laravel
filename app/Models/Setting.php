<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    public $timestamps = false;
    public $incrementing = false;
    protected $primaryKey = 'key';
    protected $keyType = 'string';
    protected $fillable = ['key', 'value'];

    /** Réglages globaux. Les réglages par type de test (type.<clé>.questions|duration|threshold) sont gérés par App\Enums\TestType. */
    public const DEFAULTS = [
        'title' => 'Évaluation des connaissances JCI',
        'logo_path' => null,
    ];

    private static function all_(): array
    {
        return Cache::rememberForever('qcm.settings', fn () => static::query()->pluck('value', 'key')->all());
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = static::all_();
        if (array_key_exists($key, $all) && $all[$key] !== null) {
            return $all[$key];
        }

        return $default ?? (self::DEFAULTS[$key] ?? null);
    }

    /** Délai de grâce après l'échéance (secondes), réglable par le formateur (0 = strict). */
    public static function graceSeconds(): int
    {
        return max(0, min(600, (int) static::get('grace_seconds', config('qcm.grace_seconds', 120))));
    }

    /** L'espace formateur n'est ouvert qu'au PC serveur (activé par défaut). */
    public static function adminLocalOnly(): bool
    {
        return (string) static::get('admin.local_only', '1') !== '0';
    }

    /** Nom « .local » mémorisable annoncé sur le réseau (mDNS) : activé par défaut. */
    public static function mdnsEnabled(): bool
    {
        return (string) static::get('room.mdns', '1') !== '0';
    }

    /** Nom court mDNS (« qcm » → qcm.local) : lettres minuscules, chiffres et tirets. */
    public static function mdnsName(): string
    {
        $n = strtolower((string) static::get('room.mdns_name', 'qcm'));

        return preg_match('/^[a-z0-9-]{1,30}$/', $n) ? $n : 'qcm';
    }

    /** Départs verrouillés par le formateur : aucun NOUVEAU test ne peut démarrer (les tests en cours continuent). */
    public static function startsLocked(): bool
    {
        return (string) static::get('starts_locked', '0') === '1';
    }

    /** Un test validé peut être rouvert pendant N minutes après sa validation (0 = désactivé, 30 par défaut). */
    public static function reopenWindowMinutes(): int
    {
        return max(0, min(240, (int) static::get('reopen_window_minutes', 30)));
    }

    /** Enregistrer les sorties de la page pendant un test (activé par défaut). */
    public static function trackLeaves(): bool
    {
        return (string) static::get('track_leaves', '1') !== '0';
    }

    /** Absence « significative » : à partir de N secondes hors de la page (5 par défaut). */
    public static function leaveMinSeconds(): int
    {
        return max(0, min(120, (int) static::get('leave_min_seconds', 5)));
    }

    /** Déconnexion de l'espace formateur après N minutes sans action (20 par défaut). */
    public static function adminIdleMinutes(): int
    {
        return max(1, min(240, (int) static::get('admin.idle_minutes', 20)));
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        Cache::forget('qcm.settings');
    }
}
