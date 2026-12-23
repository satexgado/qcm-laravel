<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use ZipArchive;

/**
 * Sauvegarde et restauration de la base SQLite PENDANT QU'ELLE EST UTILISÉE.
 *
 *  - Sauvegarde : `VACUUM INTO` produit un instantané COHÉRENT (jamais une copie brute du fichier : avec le mode WAL, un fichier
 *    copié pendant une écriture est incomplet). Il est contrôlé (`PRAGMA integrity_check`) puis placé dans un .zip avec le logo
 *    et un `manifest.json` (empreinte SHA-256, migrations, compteurs).
 *  - Restauration « à chaud » : mode maintenance, copie des tables depuis la sauvegarde dans UNE transaction exclusive (tout ou
 *    rien), sauvegarde de sécurité préalable ; les téléphones réessaient tout seuls pendant la maintenance (503).
 */
class BackupService
{
    public const FORMAT = 1;

    /** Tables volatiles : jamais sauvegardées ni restaurées. */
    private const VOLATILE = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'password_reset_tokens', 'migrations'];

    public function __construct(private ?string $connection = null)
    {
    }

    // ------------------------------------------------------------------ chemins

    public function dir(): string
    {
        $dir = config('qcm.backup_dir') ?: storage_path('app/backups');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    private function db(): \Illuminate\Database\Connection
    {
        return DB::connection($this->connection);
    }

    private function dbPath(): string
    {
        $p = $this->db()->getConfig('database');
        if (! is_string($p) || $p === ':memory:' || ! is_file($p)) {
            throw new BackupException("La base de données n'est pas un fichier SQLite : sauvegarde impossible.");
        }

        return $p;
    }

    /** Nom de fichier valide (protège contre « ../ » et les chemins arbitraires). */
    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^qcm-\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}-[a-z-]{1,30}\.zip$/', $name);
    }

    /** Entrée de logo acceptée à la restauration : exactement le format écrit par Réglages › Logo (voir SettingsController::logo). */
    public static function isLogoEntry(string $entry): bool
    {
        return (bool) preg_match('#^logos/logo-\d{1,12}\.png$#D', $entry);
    }

    public function path(string $name): string
    {
        if (! self::isValidName($name)) {
            throw new BackupException('Nom de sauvegarde invalide.');
        }
        $p = $this->dir().DIRECTORY_SEPARATOR.$name;
        if (! is_file($p)) {
            throw new BackupException('Sauvegarde introuvable.');
        }

        return $p;
    }

    // ------------------------------------------------------------------ chiffrement (facultatif)

    public function hasPassword(): bool
    {
        return (string) Setting::get('backup.password', '') !== '';
    }

    /** Le mot de passe est gardé chiffré avec la clé de CE poste : les sauvegardes automatiques en ont besoin sans saisie. */
    public function setPassword(?string $password): void
    {
        Setting::set('backup.password', $password === null || $password === '' ? null : Crypt::encryptString($password));
    }

    private function password(): ?string
    {
        if (! $this->hasPassword()) {
            return null;
        }
        try {
            return Crypt::decryptString((string) Setting::get('backup.password'));
        } catch (DecryptException) {
            // Surtout pas d'archive en clair à la place : on échoue, et l'écran Sauvegardes l'affiche.
            throw new BackupException('Le mot de passe des sauvegardes est illisible sur ce poste : saisissez-le à nouveau dans Sauvegardes.');
        }
    }

    // ------------------------------------------------------------------ sauvegarde

    /**
     * Empreinte du contenu « vivant » (réponses, tentatives, convocations, réglages…) : sert à ne pas empiler des sauvegardes
     * automatiques identiques quand rien n'a changé.
     */
    public function fingerprint(): string
    {
        $row = $this->db()->selectOne("select
            (select count(*) from attempt_answers) a,
            (select coalesce(sum(answer_ts) + sum(flag_ts), 0) from attempt_questions) b,
            (select coalesce(max(updated_at), '') || count(*) || coalesce(sum(current_index), 0) from attempts) c,
            (select coalesce(max(updated_at), '') || count(*) from invitations) d,
            (select count(*) from participants) e,
            (select coalesce(group_concat(\"key\" || coalesce(value, '')), '') from settings where \"key\" not like 'backup.%' and \"key\" not like 'room.%') f,
            (select coalesce(max(updated_at), '') || sum(is_active) from questions) g,
            (select count(*) from users) h");

        return md5(json_encode($row));
    }

    /**
     * @param  string  $reason  manuelle | auto | demarrage | arret | avant-restauration (lettres et tirets)
     * @return array<string, mixed>|null  les infos de la sauvegarde, ou null si ignorée (auto sans changement)
     */
    public function create(string $reason = 'manuelle'): ?array
    {
        $reason = preg_replace('/[^a-z-]+/', '-', strtolower($reason)) ?: 'manuelle';
        try {
            $password = $this->password();
            $fingerprint = $this->fingerprint();
            if ($reason === 'auto' && Setting::get('backup.fingerprint') === $fingerprint && $this->list() !== []) {
                return null;   // rien n'a changé depuis la dernière sauvegarde
            }

            $work = $this->dir().DIRECTORY_SEPARATOR.'.tmp-'.bin2hex(random_bytes(4));
            mkdir($work, 0775, true);
            try {
                $snapshot = $work.DIRECTORY_SEPARATOR.'database.sqlite';
                $this->db()->getPdo()->exec("VACUUM INTO '".str_replace("'", "''", str_replace('\\', '/', $snapshot))."'");

                $check = new PDO('sqlite:'.$snapshot);
                if ($check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                    throw new BackupException("L'instantané de la base n'a pas passé le contrôle d'intégrité.");
                }
                $counts = [];
                foreach (['questions', 'participants', 'invitations', 'attempts', 'attempt_answers'] as $t) {
                    $counts[$t] = (int) $check->query("select count(*) from {$t}")->fetchColumn();
                }
                $migrations = $check->query('select migration from migrations order by id')->fetchAll(PDO::FETCH_COLUMN);
                $check = null;

                $now = now();
                $logos = $this->logoFiles();
                $manifest = [
                    'app' => 'qcm', 'format' => self::FORMAT, 'created_at' => $now->toIso8601String(), 'reason' => $reason,
                    'db_sha256' => hash_file('sha256', $snapshot), 'db_bytes' => filesize($snapshot), 'migrations' => $migrations,
                    'counts' => $counts, 'logos' => array_keys($logos), 'php' => PHP_VERSION, 'laravel' => app()->version(),
                    'encrypted' => $password !== null,
                ];

                $name = 'qcm-'.$now->format('Y-m-d_H-i-s').'-'.$reason.'.zip';
                $final = $this->dir().DIRECTORY_SEPARATOR.$name;
                $zipPath = $work.DIRECTORY_SEPARATOR.'out.zip';
                $zip = new ZipArchive;
                if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                    throw new BackupException("Impossible de créer l'archive de sauvegarde.");
                }
                $zip->addFile($snapshot, 'database.sqlite');
                // Seule la base contient des données personnelles ; manifeste (compteurs) et logos restent lisibles.
                if ($password !== null && ! $zip->setEncryptionName('database.sqlite', ZipArchive::EM_AES_256, $password)) {
                    throw new BackupException('Le chiffrement de la sauvegarde a échoué : aucune archive créée.');
                }
                foreach ($logos as $entry => $file) {
                    $zip->addFile($file, $entry);
                }
                $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $zip->close();
                if (! @rename($zipPath, $final)) {
                    copy($zipPath, $final);
                }
            } finally {
                $this->rrmdir($work);
            }

            $info = ['name' => $name, 'path' => $final, 'bytes' => filesize($final)] + $manifest;
            Setting::set('backup.last_ok_at', $now->toIso8601String());
            Setting::set('backup.last_file', $name);
            Setting::set('backup.last_error', null);
            Setting::set('backup.fingerprint', $fingerprint);

            $this->copyToExtra($final, $name);
            $this->prune();

            return $info;
        } catch (\Throwable $e) {
            Setting::set('backup.last_error', now()->format('d/m/Y H:i').' — '.$e->getMessage());
            throw $e instanceof BackupException ? $e : new BackupException('Sauvegarde impossible : '.$e->getMessage(), 0, $e);
        }
    }

    /** @return array<string, string> entrée du zip => fichier réel */
    private function logoFiles(): array
    {
        $out = [];
        $disk = Storage::disk('public');
        foreach ($disk->exists('logos') ? $disk->files('logos') : [] as $f) {
            $out['logos/'.basename($f)] = $disk->path($f);
        }

        return $out;
    }

    /** Copie vers le 2ᵉ dossier (clé USB, OneDrive…). Un échec n'invalide JAMAIS la sauvegarde principale. */
    private function copyToExtra(string $file, string $name): void
    {
        $extra = trim((string) Setting::get('backup.extra_dir', ''));
        if ($extra === '') {
            Setting::set('backup.extra_error', null);

            return;
        }
        try {
            if (! is_dir($extra) && ! @mkdir($extra, 0775, true)) {
                throw new \RuntimeException("Le dossier « {$extra} » n'existe pas et n'a pas pu être créé.");
            }
            if (! @copy($file, rtrim($extra, '\\/').DIRECTORY_SEPARATOR.$name)) {
                throw new \RuntimeException("Écriture impossible dans « {$extra} » (clé débranchée ? disque plein ?).");
            }
            $this->pruneDirectory($extra);
            Setting::set('backup.extra_error', null);
            Setting::set('backup.extra_ok_at', now()->toIso8601String());
        } catch (\Throwable $e) {
            Setting::set('backup.extra_error', now()->format('d/m/Y H:i').' — '.$e->getMessage());
        }
    }

    // ------------------------------------------------------------------ liste, rétention

    /** @return array<int, array<string, mixed>> sauvegardes présentes, les plus récentes d'abord */
    public function list(): array
    {
        $out = [];
        foreach (glob($this->dir().DIRECTORY_SEPARATOR.'qcm-*.zip') ?: [] as $f) {
            $name = basename($f);
            if (! self::isValidName($name)) {
                continue;
            }
            $m = $this->readManifest($f);
            $out[] = [
                'name' => $name, 'bytes' => filesize($f), 'at' => self::timestampOf($name), 'reason' => self::reasonOf($name),
                'counts' => $m['counts'] ?? null, 'valid' => $m !== null, 'encrypted' => (bool) ($m['encrypted'] ?? false),
            ];
        }
        usort($out, fn ($a, $b) => $b['at'] <=> $a['at']);

        return $out;
    }

    public static function timestampOf(string $name): int
    {
        preg_match('/^qcm-(\d{4})-(\d{2})-(\d{2})_(\d{2})-(\d{2})-(\d{2})-/', $name, $m);

        return $m ? (int) \Illuminate\Support\Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6])->timestamp : 0;
    }

    public static function reasonOf(string $name): string
    {
        return preg_match('/^qcm-[\d_-]{19}-([a-z-]+)\.zip$/', $name, $m) ? $m[1] : 'inconnue';
    }

    /**
     * Rétention progressive (fonction pure, testée) : les 24 plus récentes ; 1 par heure pendant 48 h ; 1 par jour pendant 30 jours ;
     * toujours les 10 dernières « avant-restauration » et les 20 dernières « manuelle ».
     *
     * @param  array<string, int>  $files  nom => horodatage
     * @return array<int, string> noms à CONSERVER
     */
    public static function retain(array $files, int $now): array
    {
        arsort($files);
        $keep = [];
        $i = 0;
        $hours = [];
        $days = [];
        $kinds = ['avant-restauration' => 0, 'avant-purge' => 0, 'manuelle' => 0];
        foreach ($files as $name => $ts) {
            $age = $now - $ts;
            if ($i++ < 24) {
                $keep[$name] = true;
            }
            if ($age <= 48 * 3600 && ! isset($hours[intdiv($ts, 3600)])) {
                $hours[intdiv($ts, 3600)] = true;
                $keep[$name] = true;
            }
            if ($age <= 30 * 86400 && ! isset($days[intdiv($ts, 86400)])) {
                $days[intdiv($ts, 86400)] = true;
                $keep[$name] = true;
            }
            $r = self::reasonOf($name);
            if (isset($kinds[$r]) && $kinds[$r]++ < ($r === 'manuelle' ? 20 : 10)) {
                $keep[$name] = true;
            }
        }

        return array_keys($keep);
    }

    public function prune(): int
    {
        return $this->pruneDirectory($this->dir());
    }

    private function pruneDirectory(string $dir): int
    {
        $files = [];
        foreach (glob(rtrim($dir, '\\/').DIRECTORY_SEPARATOR.'qcm-*.zip') ?: [] as $f) {
            if (self::isValidName(basename($f))) {
                $files[basename($f)] = self::timestampOf(basename($f));
            }
        }
        $keep = array_flip(self::retain($files, time()));
        $n = 0;
        foreach ($files as $name => $ts) {
            if (! isset($keep[$name]) && @unlink(rtrim($dir, '\\/').DIRECTORY_SEPARATOR.$name)) {
                $n++;
            }
        }

        return $n;
    }

    public function delete(string $name): void
    {
        @unlink($this->path($name));
    }

    // ------------------------------------------------------------------ contrôle d'un fichier de sauvegarde

    /** @return array<string, mixed>|null manifeste si le zip en contient un valide, sinon null */
    public function readManifest(string $zipPath): ?array
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return null;
        }
        $raw = $zip->getFromName('manifest.json');
        $zip->close();
        $m = $raw ? json_decode($raw, true) : null;

        return is_array($m) && ($m['app'] ?? null) === 'qcm' ? $m : null;
    }

    /**
     * Vérifie un fichier de sauvegarde SANS rien modifier. Retourne le manifeste ; lève BackupException avec un message clair sinon.
     *
     * @return array<string, mixed>
     */
    public function verify(string $zipPath, ?string $extractDbTo = null, ?string $password = null): array
    {
        $zip = new ZipArchive;
        if (! is_file($zipPath) || $zip->open($zipPath) !== true) {
            throw new BackupException("Ce fichier n'est pas une archive .zip valide.");
        }
        $raw = $zip->getFromName('manifest.json');
        $m = $raw ? json_decode($raw, true) : null;
        if (! is_array($m) || ($m['app'] ?? null) !== 'qcm' || ($m['format'] ?? null) !== self::FORMAT) {
            $zip->close();
            throw new BackupException("Ce fichier n'est pas une sauvegarde du QCM (manifeste absent ou d'un autre format).");
        }
        $encrypted = (($zip->statName('database.sqlite') ?: [])['encryption_method'] ?? 0) !== 0;
        if (! $encrypted) {
            $db = $zip->getFromName('database.sqlite');
        } else {
            // Le mot de passe saisi d'abord, sinon celui de ce poste (cas courant : on restaure ses propres sauvegardes).
            $stored = null;
            try {
                $stored = $this->password();
            } catch (BackupException) {
            }
            $db = false;
            foreach (array_filter([$password, $stored], fn ($p) => $p !== null && $p !== '') as $candidate) {
                $zip->setPassword($candidate);
                if (($db = @$zip->getFromName('database.sqlite')) !== false) {
                    break;
                }
            }
            if ($db === false) {
                $zip->close();
                throw new BackupException('Sauvegarde chiffrée : mot de passe manquant ou incorrect.');
            }
        }
        $zip->close();
        if ($db === false || hash('sha256', $db) !== ($m['db_sha256'] ?? null)) {
            throw new BackupException('La sauvegarde est corrompue ou a été modifiée (empreinte incorrecte).');
        }

        $tmp = $extractDbTo ?? tempnam(sys_get_temp_dir(), 'qcmchk');
        file_put_contents($tmp, $db);
        try {
            $pdo = new PDO('sqlite:'.$tmp);
            if ($pdo->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
                throw new BackupException('La base contenue dans la sauvegarde est endommagée.');
            }
            $theirs = $pdo->query('select migration from migrations')->fetchAll(PDO::FETCH_COLUMN);
            $pdo = null;
        } catch (BackupException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new BackupException("La base contenue dans la sauvegarde est illisible : {$e->getMessage()}");
        } finally {
            if ($extractDbTo === null) {
                @unlink($tmp);
            }
        }

        $ours = $this->db()->table('migrations')->pluck('migration')->all();
        $newer = array_diff($theirs, $ours);
        if ($newer) {
            throw new BackupException("Cette sauvegarde vient d'une version plus récente de l'application (".count($newer).' mise(s) à jour de base inconnue(s)). Mettez d\'abord l\'application à jour.');
        }

        return $m;
    }

    // ------------------------------------------------------------------ restauration

    /**
     * Restaure une sauvegarde, À CHAUD. Tout ou rien : en cas d'erreur la base reste exactement comme avant.
     *
     * @return array<string, mixed> manifeste restauré + nom de la sauvegarde de sécurité
     */
    public function restore(string $name, ?string $password = null): array
    {
        $zipPath = $this->path($name);
        $work = $this->dir().DIRECTORY_SEPARATOR.'.tmp-'.bin2hex(random_bytes(4));
        mkdir($work, 0775, true);
        $maintenance = app()->maintenanceMode();
        $wasDown = app()->isDownForMaintenance();

        try {
            $backupDb = $work.DIRECTORY_SEPARATOR.'database.sqlite';
            $manifest = $this->verify($zipPath, $backupDb, $password);
            // Le mot de passe des sauvegardes reste celui de CE poste (celui de l'archive est chiffré avec la clé d'un autre).
            $keepPassword = Setting::get('backup.password');

            // 1) filet de sécurité : l'état actuel est sauvegardé avant tout
            $safety = $this->create('avant-restauration');

            // 2) maintenance : les téléphones reçoivent « 503 » et réessaient tout seuls (aucune réponse perdue)
            if (! $wasDown) {
                $maintenance->activate(['retry' => 5, 'refresh' => 5, 'secret' => null, 'status' => 503, 'template' => null, 'redirect' => null]);
            }

            // 3) échange des données dans UNE transaction exclusive (connexion dédiée : réglages PRAGMA maîtrisés)
            $this->swapData($backupDb);

            // 4) logos (fichiers) et caches
            $this->restoreLogos($zipPath);
            Cache::forget('qcm.settings');
            Setting::set('backup.last_error', null);
            Setting::set('backup.password', $keepPassword);

            return $manifest + ['safety' => $safety['name'] ?? null];
        } finally {
            if (! $wasDown && $maintenance->active()) {
                $maintenance->deactivate();
            }
            $this->rrmdir($work);
        }
    }

    private function swapData(string $backupDb): void
    {
        $pdo = new PDO('sqlite:'.$this->dbPath());
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 60000');
        $pdo->exec("ATTACH DATABASE '".str_replace("'", "''", str_replace('\\', '/', $backupDb))."' AS bk");
        $pdo->exec('PRAGMA foreign_keys = OFF');      // hors transaction ; contrôlé à la fin par foreign_key_check

        $tables = $pdo->query("select name from main.sqlite_master where type = 'table' and name not like 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
        $backupTables = $pdo->query("select name from bk.sqlite_master where type = 'table'")->fetchAll(PDO::FETCH_COLUMN);

        $pdo->exec('BEGIN EXCLUSIVE');
        try {
            foreach ($tables as $t) {
                if (in_array($t, self::VOLATILE, true)) {
                    continue;
                }
                if (! in_array($t, $backupTables, true)) {
                    // Table créée après cette sauvegarde (ex. journal des sorties) : elle n'avait aucune ligne à l'époque.
                    $pdo->exec("DELETE FROM main.\"{$t}\"");

                    continue;
                }
                // Colonnes communes (une sauvegarde plus ancienne peut ignorer des colonnes récentes : elles prennent leur valeur par défaut).
                $mine = array_column($pdo->query("pragma main.table_info(\"{$t}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
                $theirs = array_column($pdo->query("pragma bk.table_info(\"{$t}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
                $cols = implode(', ', array_map(fn ($c) => "\"{$c}\"", array_values(array_intersect($mine, $theirs))));
                $pdo->exec("DELETE FROM main.\"{$t}\"");
                $pdo->exec("INSERT INTO main.\"{$t}\" ({$cols}) SELECT {$cols} FROM bk.\"{$t}\"");
            }
            if (in_array('sqlite_sequence', array_column($pdo->query("select name from bk.sqlite_master where name = 'sqlite_sequence'")->fetchAll(PDO::FETCH_ASSOC), 'name'), true)) {
                $pdo->exec('DELETE FROM main.sqlite_sequence');
                $pdo->exec('INSERT INTO main.sqlite_sequence SELECT * FROM bk.sqlite_sequence');
            }
            if ($pdo->query('PRAGMA main.foreign_key_check')->fetchAll() !== []) {
                throw new BackupException("La sauvegarde est incohérente (références brisées) : restauration annulée, rien n'a été modifié.");
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
            }
            throw $e instanceof BackupException ? $e : new BackupException("Restauration annulée (rien n'a été modifié) : ".$e->getMessage(), 0, $e);
        } finally {
            try {
                $pdo->exec('PRAGMA foreign_keys = ON');
                $pdo->exec('DETACH DATABASE bk');
            } catch (\Throwable) {
            }
            $pdo = null;
        }
    }

    private function restoreLogos(string $zipPath): void
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            return;
        }
        $disk = Storage::disk('public');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            // Uniquement les logos tels que l'application les crée (logo-<horodatage>.png) : un fichier .php glissé dans une
            // sauvegarde piégée serait sinon écrit dans public/storage et exécuté par Apache.
            if (self::isLogoEntry($n)) {
                $entries[] = $n;
            }
        }
        if ($entries) {
            foreach ($disk->files('logos') as $old) {
                $disk->delete($old);
            }
            foreach ($entries as $n) {
                $disk->put('logos/'.basename($n), $zip->getFromName($n));
            }
        }
        $zip->close();
    }

    // ------------------------------------------------------------------ téléversement

    /** Range un fichier téléversé dans le dossier des sauvegardes après l'avoir vérifié. Retourne son nom. */
    public function import(string $uploadedPath, ?string $password = null): string
    {
        $m = $this->verify($uploadedPath, null, $password);
        $ts = isset($m['created_at']) ? \Illuminate\Support\Carbon::parse($m['created_at']) : now();
        for ($i = 0; ; $i++) {   // deux imports de la même seconde : on décale d'une seconde
            $name = 'qcm-'.$ts->copy()->addSeconds($i)->format('Y-m-d_H-i-s').'-importee.zip';
            $dest = $this->dir().DIRECTORY_SEPARATOR.$name;
            if (! is_file($dest)) {
                break;
            }
        }
        copy($uploadedPath, $dest);

        return $name;
    }

    private function rrmdir(string $dir): void
    {
        foreach (glob($dir.DIRECTORY_SEPARATOR.'{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (in_array(basename($f), ['.', '..'], true)) {
                continue;
            }
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($dir);
    }
}
