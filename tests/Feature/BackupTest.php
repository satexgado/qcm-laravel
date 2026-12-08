<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Invitation;
use App\Models\Setting;
use App\Models\User;
use App\Services\BackupException;
use App\Services\BackupService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use PDO;
use ZipArchive;

/** Sauvegardes cohérentes à chaud, restauration tout-ou-rien, accès admin. */
class BackupTest extends FileDbTestCase
{
    private BackupService $svc;

    private int $crafted = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = new BackupService;
        $this->makeBank();
    }

    /** Ouvre le .sqlite contenu dans un zip de sauvegarde. */
    private function openBackupDb(string $name): PDO
    {
        $zip = new ZipArchive;
        $zip->open($this->svc->path($name));
        $tmp = $this->tmp.DIRECTORY_SEPARATOR.'extract-'.bin2hex(random_bytes(3)).'.sqlite';
        file_put_contents($tmp, $zip->getFromName('database.sqlite'));
        $zip->close();

        return new PDO('sqlite:'.$tmp);
    }

    /** Fabrique une sauvegarde « trafiquée » à partir d'une vraie, en gardant manifeste et empreinte cohérents. */
    private function craft(string $fromName, callable $mutateDb, ?callable $mutateManifest = null): string
    {
        $dbFile = $this->tmp.DIRECTORY_SEPARATOR.'craft-'.bin2hex(random_bytes(3)).'.sqlite';
        $zip = new ZipArchive;
        $zip->open($this->svc->path($fromName));
        file_put_contents($dbFile, $zip->getFromName('database.sqlite'));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $zip->close();

        $pdo = new PDO('sqlite:'.$dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $mutateDb($pdo);
        $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        $pdo = null;

        $manifest['db_sha256'] = hash_file('sha256', $dbFile);
        if ($mutateManifest) {
            $manifest = $mutateManifest($manifest);
        }
        $name = sprintf('qcm-2026-01-01_00-00-%02d-importee.zip', ++$this->crafted);   // un nom distinct par fichier fabriqué
        $out = new ZipArchive;
        $out->open($this->svc->dir().DIRECTORY_SEPARATOR.$name, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $out->addFile($dbFile, 'database.sqlite');
        $out->addFromString('manifest.json', json_encode($manifest));
        $out->close();

        return $name;
    }

    // ---------------------------------------------------------------- contenu d'une sauvegarde

    public function test_backup_zip_has_manifest_integrity_and_logo(): void
    {
        Storage::disk('public')->put('logos/logo-1.png', 'PNGDATA');
        $this->makeAttemptWithAnswers(5);

        $info = $this->svc->create('manuelle');

        $this->assertMatchesRegularExpression('/^qcm-\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}-manuelle\.zip$/', $info['name']);
        $m = $this->svc->verify($this->svc->path($info['name']));
        $this->assertSame(1, $m['counts']['attempts']);
        $this->assertSame(5, $m['counts']['attempt_answers']);
        $this->assertSame(30, $m['counts']['questions']);
        $this->assertContains('logos/logo-1.png', $m['logos']);
        $this->assertContains('2026_10_09_000000_add_sync_columns', $m['migrations']);

        $pdo = $this->openBackupDb($info['name']);
        $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
        $this->assertSame(5, (int) $pdo->query('select count(*) from attempt_answers')->fetchColumn());
        $this->assertSame(Setting::get('backup.last_file'), $info['name']);
    }

    public function test_snapshot_is_consistent_while_another_process_is_writing(): void
    {
        $root = dirname(__DIR__, 2);
        $env = array_merge(getenv(), ['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $this->dbFile(), 'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array', 'LOG_CHANNEL' => 'null', 'APP_DEBUG' => 'false']);

        // Un autre processus crée des tentatives en continu (chaque tentative = une transaction de 21 lignes liées).
        $until = microtime(true) + 6;
        $writer = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $root.'/tests/Support/concurrency_worker.php', 'writer', (string) $until],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);

        usleep(1500000);   // laisse le processus démarrer
        $names = [];
        for ($i = 0; $i < 8; $i++) {
            $names[] = $this->svc->create('manuelle')['name'];
            usleep(300000);
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($writer);
        $written = json_decode($out, true)['written'] ?? 0;
        $this->assertGreaterThan(20, $written, "Le processus écrivain n'a rien écrit : {$err}");

        // Chaque instantané est sain ET atomique : aucune tentative « à moitié écrite ».
        $sizes = [];
        foreach ($names as $name) {
            $pdo = $this->openBackupDb($name);
            $this->assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn(), $name);
            $broken = (int) $pdo->query('select count(*) from attempts a where (select count(*) from attempt_questions q where q.attempt_id = a.id) <> 20')->fetchColumn();
            $this->assertSame(0, $broken, "{$name} : tentative incomplète dans l'instantané (copie non cohérente).");
            $sizes[] = (int) $pdo->query('select count(*) from attempts')->fetchColumn();
        }
        $this->assertGreaterThan($sizes[0], end($sizes), "Les sauvegardes auraient dû voir l'écriture progresser (test non concluant).");
    }

    // ---------------------------------------------------------------- rétention (fonction pure)

    public function test_retention_policy(): void
    {
        $now = strtotime('2026-10-10 12:00:00');
        $files = [];
        $mk = fn (int $ts, string $r) => 'qcm-'.date('Y-m-d_H-i-s', $ts).'-'.$r.'.zip';
        for ($i = 0; $i < 60; $i++) {                       // 60 sauvegardes toutes les 10 min (10 h)
            $files[$mk($now - $i * 600, 'auto')] = $now - $i * 600;
        }
        for ($d = 3; $d <= 40; $d++) {                      // 1 par heure pendant 40 jours à 12:00 + 12:30
            $files[$mk($now - $d * 86400, 'auto')] = $now - $d * 86400;
            $files[$mk($now - $d * 86400 + 1800, 'auto')] = $now - $d * 86400 + 1800;
        }
        $old = $mk($now - 60 * 86400, 'manuelle');
        $files[$old] = $now - 60 * 86400;                    // vieille sauvegarde manuelle
        $safety = $mk($now - 90 * 86400, 'avant-restauration');
        $files[$safety] = $now - 90 * 86400;

        $keep = BackupService::retain($files, $now);

        // les 24 plus récentes sont gardées
        foreach (array_slice(array_keys($files), 0, 24) as $recent) {
            $this->assertContains($recent, $keep);
        }
        // une seule par jour au-delà de 48 h : parmi les deux sauvegardes d'un même jour lointain, une seule survit
        $day = $now - 10 * 86400;
        $same = array_filter(array_keys($files), fn ($n) => intdiv(BackupService::timestampOf($n), 86400) === intdiv($day, 86400));
        $this->assertCount(1, array_intersect($same, $keep));
        // rien de plus de 30 jours, SAUF manuelles / avant-restauration
        $tooOld = array_filter($keep, fn ($n) => $now - BackupService::timestampOf($n) > 30 * 86400 && BackupService::reasonOf($n) === 'auto');
        $this->assertSame([], array_values($tooOld));
        $this->assertContains($old, $keep);
        $this->assertContains($safety, $keep);
        $this->assertLessThan(count($files), count($keep));
        $this->assertLessThan(80, count($keep), 'La rétention doit rester bornée.');
    }

    // ---------------------------------------------------------------- restauration

    public function test_restore_round_trip_gives_back_exactly_the_saved_state(): void
    {
        Storage::disk('public')->put('logos/logo-1700000001.png', 'LOGO-A');
        Invitation::create(['code' => 'AAAAA-BBBBB', 'participant_id' => \App\Models\Participant::create(['key' => 'X|Y', 'nom' => 'X', 'prenom' => 'Y'])->id, 'type' => 'normale']);
        $a = $this->makeAttemptWithAnswers(6);
        User::factory()->create(['email' => 'admin@test.test']);
        $before = $this->snapshotTables();
        $name = $this->svc->create('manuelle')['name'];

        // Dégâts : réponses effacées, convocation supprimée, nouvelle tentative, logo changé, réglage modifié
        AttemptAnswer::query()->delete();
        Invitation::query()->delete();
        $this->makeAttemptWithAnswers(3);
        Storage::disk('public')->delete('logos/logo-1700000001.png');
        Storage::disk('public')->put('logos/logo-1700000002.png', 'LOGO-B');
        Setting::set('title', 'Autre titre');
        $this->assertNotSame($before, $this->snapshotTables());

        $r = $this->svc->restore($name);

        $this->assertSame($before, $this->snapshotTables(), "L'état restauré doit être identique à l'état sauvegardé.");
        $this->assertTrue(Storage::disk('public')->exists('logos/logo-1700000001.png'));
        $this->assertFalse(Storage::disk('public')->exists('logos/logo-1700000002.png'));
        $this->assertSame('avant-restauration', BackupService::reasonOf($r['safety']));
        $this->assertFalse(app()->isDownForMaintenance(), 'La maintenance doit être levée.');

        // l'application fonctionne ensuite normalement (séquences d'identifiants cohérentes)
        $n = $this->makeAttemptWithAnswers(2);
        $this->assertGreaterThan($a->id, $n->id);

        // et l'état d'AVANT la restauration est conservé dans la sauvegarde de sécurité
        $pdo = $this->openBackupDb($r['safety']);
        $this->assertSame(2, (int) $pdo->query('select count(*) from attempts')->fetchColumn(), 'Sécurité : attente de 2 tentatives (celle sauvegardée supprimée par erreur + la nouvelle).');
    }

    public function test_restore_never_writes_anything_but_png_logos_from_a_trapped_backup(): void
    {
        Storage::disk('public')->put('logos/logo-1700000001.png', 'LOGO');
        $this->makeAttemptWithAnswers(1);
        $name = $this->svc->create('manuelle')['name'];

        // Sauvegarde « piégée » : un script PHP et d'autres fichiers glissés à côté du logo (empreinte de la base inchangée).
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($this->svc->path($name)));
        foreach (['logos/shell.php', 'logos/logo-1.php', 'logos/logo-1.php.png', 'logos/x.phtml', 'logos/../../evil.php', 'logos/sub/logo-2.png'] as $evil) {
            $zip->addFromString($evil, '<?php echo "pwned";');
        }
        $zip->close();

        $this->svc->restore($name);

        $this->assertSame(['logos/logo-1700000001.png'], Storage::disk('public')->files('logos', true));
        foreach (['logos/shell.php', 'logos/logo-1.php', 'logos/logo-1.php.png', 'logos/x.phtml', 'evil.php', 'logos/sub/logo-2.png'] as $f) {
            $this->assertFalse(Storage::disk('public')->exists($f), "« {$f} » ne doit jamais être écrit.");
        }
    }

    public function test_logo_entry_filter(): void
    {
        foreach (['logos/logo-1700000001.png', 'logos/logo-1.png'] as $ok) {
            $this->assertTrue(BackupService::isLogoEntry($ok), $ok);
        }
        foreach (['logos/logo-1.php', 'logos/logo-1.png.php', 'logos/logo-1.php.png', 'logos/logo-A.png', 'logos/../logo-1.png', 'logos/sub/logo-1.png', "logos/logo-1.png\n", 'logos\\logo-1.png', 'logo-1.png'] as $bad) {
            $this->assertFalse(BackupService::isLogoEntry($bad), $bad);
        }
    }

    public function test_invalid_files_are_rejected_with_a_clear_message(): void
    {
        $this->makeAttemptWithAnswers(1);
        $good = $this->svc->create('manuelle')['name'];
        $cases = [];

        $notZip = $this->tmp.DIRECTORY_SEPARATOR.'faux.zip';
        file_put_contents($notZip, 'ceci n\'est pas une archive');
        $cases["pas un zip"] = [$notZip, 'archive .zip valide'];

        $noManifest = $this->tmp.DIRECTORY_SEPARATOR.'sans-manifeste.zip';
        $z = new ZipArchive;
        $z->open($noManifest, ZipArchive::CREATE);
        $z->addFromString('database.sqlite', 'x');
        $z->close();
        $cases['sans manifeste'] = [$noManifest, 'pas une sauvegarde du QCM'];

        $other = $this->craft($good, fn () => null, fn ($m) => ['app' => 'autre-logiciel'] + $m);
        $cases['autre logiciel'] = [$this->svc->path($other), 'pas une sauvegarde du QCM'];

        $tamper = $this->craft($good, fn () => null, fn ($m) => ['db_sha256' => str_repeat('0', 64)] + $m);
        $cases['empreinte falsifiée'] = [$this->svc->path($tamper), 'corrompue ou a été modifiée'];

        $corrupt = $this->craft($good, function (PDO $p) {
            $p->exec('PRAGMA journal_mode = DELETE');
        });
        $raw = file_get_contents($this->svc->path($corrupt));  // zip valide dont on casse ensuite la base : on reconstruit avec une base tronquée
        @unlink($this->svc->path($corrupt));
        $trunc = $this->tmp.DIRECTORY_SEPARATOR.'tronquee.zip';
        $db = $this->tmp.DIRECTORY_SEPARATOR.'trunc.sqlite';
        file_put_contents($db, substr(file_get_contents($this->dbFile()), 0, 2048));
        $z = new ZipArchive;
        $z->open($trunc, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFile($db, 'database.sqlite');
        $z->addFromString('manifest.json', json_encode(['app' => 'qcm', 'format' => 1, 'db_sha256' => hash_file('sha256', $db)]));
        $z->close();
        $cases['base endommagée'] = [$trunc, ''];   // message variable (endommagée / illisible) : on vérifie seulement le rejet

        $newer = $this->craft($good, fn (PDO $p) => $p->exec("insert into migrations (migration, batch) values ('2099_01_01_000000_futur', 99)"));
        $cases['sauvegarde plus récente'] = [$this->svc->path($newer), 'version plus récente'];

        foreach ($cases as $label => [$path, $needle]) {
            try {
                $this->svc->verify($path);
                $this->fail("« {$label} » aurait dû être refusé.");
            } catch (BackupException $e) {
                $this->assertStringContainsString($needle, $e->getMessage(), $label);
            }
        }
    }

    public function test_failed_restore_changes_nothing_and_lifts_maintenance(): void
    {
        $this->makeAttemptWithAnswers(4);
        $good = $this->svc->create('manuelle')['name'];

        // Sauvegarde d'apparence valide mais incohérente : une ligne orpheline (référence brisée)
        $bad = $this->craft($good, function (PDO $p) {
            $p->exec('PRAGMA foreign_keys = OFF');
            $p->exec('insert into attempt_answers (attempt_question_id, question_option_id) values (999999, 999999)');
        });

        $this->makeAttemptWithAnswers(2);   // l'état actuel diffère de la sauvegarde
        $before = $this->snapshotTables();

        try {
            $this->svc->restore($bad);
            $this->fail('La restauration incohérente aurait dû échouer.');
        } catch (BackupException $e) {
            $this->assertStringContainsString('incohérente', $e->getMessage());
        }

        $this->assertSame($before, $this->snapshotTables(), "Échec : la base doit être EXACTEMENT comme avant (tout ou rien).");
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame('ok', DB::selectOne('pragma integrity_check')->integrity_check);
    }

    public function test_an_older_backup_without_recent_columns_restores_with_defaults(): void
    {
        $this->makeAttemptWithAnswers(3);
        $good = $this->svc->create('manuelle')['name'];

        // Sauvegarde « d'avant la phase 2 » : colonnes de resynchronisation absentes et migration inconnue
        $old = $this->craft($good, function (PDO $p) {
            $p->exec('alter table attempts drop column late_sync_count');
            $p->exec('alter table attempt_questions drop column answer_ts');
            $p->exec('alter table attempt_questions drop column flag_ts');
            $p->exec("delete from migrations where migration = '2026_10_09_000000_add_sync_columns'");
        });

        $this->svc->restore($old);

        $this->assertSame(3, AttemptAnswer::count());
        $this->assertSame(0, (int) Attempt::first()->late_sync_count);
        $this->assertSame(0, (int) DB::table('attempt_questions')->first()->answer_ts);
        // la base reste utilisable
        $this->makeAttemptWithAnswers(1);
    }

    // ---------------------------------------------------------------- automatique, second dossier

    public function test_auto_backup_is_skipped_when_nothing_changed_but_manual_never_is(): void
    {
        $this->makeAttemptWithAnswers(2);
        $this->assertNotNull($this->svc->create('auto'));
        $this->assertNull($this->svc->create('auto'), 'Rien n\'a changé : pas de nouvelle sauvegarde automatique.');
        $this->assertNotNull($this->svc->create('manuelle'), 'Une sauvegarde manuelle est toujours faite.');

        $a = Attempt::first();
        $it = $a->items()->with('question.options')->skip(10)->first();
        app(\App\Services\AttemptService::class)->answer($a, $it->question_id, [$it->option_order[1]]);
        $this->assertNotNull($this->svc->create('auto'), 'Une réponse de plus : nouvelle sauvegarde.');
    }

    public function test_copy_to_a_second_folder_and_its_failure_never_breaks_the_main_backup(): void
    {
        $extra = $this->tmp.DIRECTORY_SEPARATOR.'cle-usb';
        Setting::set('backup.extra_dir', $extra);

        $info = $this->svc->create('manuelle');
        $this->assertFileExists($extra.DIRECTORY_SEPARATOR.$info['name']);
        $this->assertNull(Setting::get('backup.extra_error'));

        // Dossier impossible : « fichier » à la place d'un dossier (clé USB débranchée)
        $blocked = $this->tmp.DIRECTORY_SEPARATOR.'bloque';
        file_put_contents($blocked, 'je suis un fichier');
        Setting::set('backup.extra_dir', $blocked.DIRECTORY_SEPARATOR.'sous-dossier');

        sleep(1);   // un nom de fichier par seconde
        $second = $this->svc->create('manuelle');
        $this->assertFileExists($second['path'], 'La sauvegarde principale doit réussir malgré le second dossier cassé.');
        $this->assertNotNull(Setting::get('backup.extra_error'));
        $this->assertNull(Setting::get('backup.last_error'));
    }

    public function test_command_and_schedule(): void
    {
        $this->makeAttemptWithAnswers(1);
        $this->artisan('qcm:backup')->expectsOutputToContain('Sauvegarde créée')->assertSuccessful();
        $this->artisan('qcm:backup', ['--reason' => 'auto'])->expectsOutputToContain('Aucun changement')->assertSuccessful();

        $cmds = collect(Schedule::events())->map(fn ($e) => $e->command)->implode(' | ');
        $this->assertStringContainsString('qcm:backup --reason=auto', $cmds);
        $this->assertStringContainsString('qcm:close-expired', $cmds);
        $e = collect(Schedule::events())->first(fn ($e) => str_contains($e->command, 'qcm:backup'));
        $this->assertSame('*/10 * * * *', $e->expression);
    }

    public function test_restore_command_lists_and_restores(): void
    {
        $a = $this->makeAttemptWithAnswers(4);
        $name = $this->svc->create('manuelle')['name'];
        AttemptAnswer::query()->delete();

        $this->artisan('qcm:restore')->expectsOutputToContain($name)->assertSuccessful();
        $this->artisan('qcm:restore', ['file' => $name, '--yes' => true])->expectsOutputToContain('Restauration terminée')->assertSuccessful();
        $this->assertSame(4, AttemptAnswer::count());
        $this->artisan('qcm:restore', ['file' => 'qcm-9999-99-99_00-00-00-x.zip', '--yes' => true])->assertFailed();
    }

    // ---------------------------------------------------------------- accès HTTP (admin)

    public function test_only_the_admin_reaches_backups(): void
    {
        $name = $this->svc->create('manuelle')['name'];
        $this->get('/admin/backups')->assertRedirect(route('admin.login'));
        $this->post('/admin/backups')->assertRedirect(route('admin.login'));
        $this->get("/admin/backups/{$name}/download")->assertRedirect(route('admin.login'));
        $this->post("/admin/backups/{$name}/restore", ['confirm' => 'RESTAURER'])->assertRedirect(route('admin.login'));
        $this->post('/admin/backups/upload')->assertRedirect(route('admin.login'));
        $this->delete("/admin/backups/{$name}")->assertRedirect(route('admin.login'));
    }

    public function test_admin_screen_create_download_delete_and_name_validation(): void
    {
        $this->actingAs(User::factory()->create());
        $this->get('/admin/backups')->assertOk()->assertSee('Aucune sauvegarde');

        $this->post('/admin/backups')->assertRedirect();
        $name = $this->svc->list()[0]['name'];
        $this->get('/admin/backups')->assertOk()->assertSee($name)->assertSee('Télécharger')->assertSee('Sauvegarder maintenant');

        $r = $this->get("/admin/backups/{$name}/download")->assertOk();
        $this->assertSame('application/zip', $r->headers->get('Content-Type'));
        $this->assertSame(file_get_contents($this->svc->path($name)), $r->streamedContent());

        // Noms invalides ou tentatives de sortie du dossier : 404, jamais un fichier arbitraire
        foreach (['database.sqlite', '..', 'qcm-x.zip', '.env', 'qcm-2026-01-01_00-00-00-auto.zip', '..%2F..%2F.env', 'C:/Windows/win.ini'] as $bad) {
            $this->get('/admin/backups/'.$bad.'/download')->assertNotFound();
        }
        $this->delete('/admin/backups/'.rawurlencode('../../database/database.sqlite'))->assertNotFound();

        $this->delete("/admin/backups/{$name}")->assertRedirect();
        $this->assertSame([], $this->svc->list());
    }

    public function test_upload_validates_the_file_and_stores_a_valid_backup(): void
    {
        $this->actingAs(User::factory()->create());
        $name = $this->svc->create('manuelle')['name'];
        $copy = $this->tmp.DIRECTORY_SEPARATOR.'export.zip';
        copy($this->svc->path($name), $copy);
        $this->svc->delete($name);

        $this->post('/admin/backups/upload', ['file' => UploadedFile::fake()->createWithContent('x.zip', 'pas un zip')])->assertSessionHasErrors('file');
        $this->assertSame([], $this->svc->list());

        $this->post('/admin/backups/upload', ['file' => new UploadedFile($copy, 'export.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();
        $list = $this->svc->list();
        $this->assertCount(1, $list);
        $this->assertSame('importee', $list[0]['reason']);
    }

    public function test_restore_from_admin_needs_the_confirmation_word(): void
    {
        $this->actingAs(User::factory()->create());
        $this->makeAttemptWithAnswers(4);
        $name = $this->svc->create('manuelle')['name'];
        AttemptAnswer::query()->delete();

        $this->post("/admin/backups/{$name}/restore", [])->assertRedirect();
        $this->post("/admin/backups/{$name}/restore", ['confirm' => 'oui'])->assertRedirect();
        $this->assertSame(0, AttemptAnswer::count(), 'Sans le mot RESTAURER, rien ne doit changer.');

        $this->post("/admin/backups/{$name}/restore", ['confirm' => ' restaurer '])->assertRedirect()->assertSessionHas('status');
        $this->assertSame(4, AttemptAnswer::count());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_second_folder_setting_is_tested_immediately(): void
    {
        $this->actingAs(User::factory()->create());
        $extra = $this->tmp.DIRECTORY_SEPARATOR.'copie';

        $this->post('/admin/backups/settings', ['extra_dir' => $extra])->assertRedirect()->assertSessionHas('status', fn ($s) => str_contains($s, 'copiée'));
        $this->assertCount(1, glob($extra.DIRECTORY_SEPARATOR.'qcm-*.zip'));
        $this->assertSame($extra, Setting::get('backup.extra_dir'));

        $this->post('/admin/backups/settings', ['extra_dir' => ''])->assertRedirect();
        $this->assertNull(Setting::get('backup.extra_dir'));
    }
}
