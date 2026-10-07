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

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        Cache::forget('qcm.settings');
    }
}
