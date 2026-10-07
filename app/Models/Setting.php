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

    public const DEFAULTS = [
        'threshold' => 60,
        'duration_min' => null, // repli : config('qcm.default_duration_min')
        'questions_count' => null, // repli : config('qcm.questions_per_attempt')
        'title' => 'Évaluation des connaissances JCI',
        'access_code' => null,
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

        if ($key === 'duration_min') {
            return $default ?? config('qcm.default_duration_min');
        }

        return $default ?? (self::DEFAULTS[$key] ?? null);
    }

    /** Nombre de questions par tentative (réglage formateur, sinon valeur par défaut de config/qcm.php). */
    public static function questionsCount(): int
    {
        return max(1, (int) (static::get('questions_count') ?? config('qcm.questions_per_attempt')));
    }

    public static function set(string $key, mixed $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) $value]);
        Cache::forget('qcm.settings');
    }
}
