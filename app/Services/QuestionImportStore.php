<?php

namespace App\Services;

use Illuminate\Support\Facades\File;

/**
 * Copie de travail d'un import Excel (aperçu modifiable) : fichier JSON privé dans storage/app/imports, nommé par un jeton
 * aléatoire, lié à l'utilisateur qui l'a créé, valable 30 minutes. Rien du contenu n'est jamais relu depuis le navigateur.
 */
class QuestionImportStore
{
    public const TTL = 1800;

    private static function dir(): string
    {
        $d = storage_path('app/imports');
        File::ensureDirectoryExists($d);

        return $d;
    }

    public static function validToken(string $token): bool
    {
        return (bool) preg_match('/^[a-f0-9]{40}$/', $token);
    }

    public static function path(string $token): string
    {
        return self::dir().DIRECTORY_SEPARATOR.$token.'.json';
    }

    /** @param array<string, mixed> $payload */
    public static function create(int $userId, array $payload): string
    {
        self::purge();
        $token = bin2hex(random_bytes(20));
        self::write($token, ['user_id' => $userId, 'created' => time()] + $payload);

        return $token;
    }

    /** @return array<string, mixed>|null  null si le jeton est inconnu, expiré ou appartient à un autre utilisateur */
    public static function load(string $token, int $userId): ?array
    {
        if (! self::validToken($token) || ! is_file(self::path($token))) {
            return null;
        }
        $data = json_decode((string) file_get_contents(self::path($token)), true);
        if (! is_array($data) || ($data['user_id'] ?? null) !== $userId || time() - (int) ($data['created'] ?? 0) > self::TTL) {
            return null;
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public static function write(string $token, array $data): void
    {
        file_put_contents(self::path($token), json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
    }

    public static function delete(string $token): void
    {
        if (self::validToken($token) && is_file(self::path($token))) {
            @unlink(self::path($token));
        }
    }

    /** Supprime les copies de travail périmées. */
    public static function purge(): void
    {
        foreach (glob(self::dir().DIRECTORY_SEPARATOR.'*.json') ?: [] as $f) {
            if (time() - (int) @filemtime($f) > self::TTL * 2) {
                @unlink($f);
            }
        }
    }
}
