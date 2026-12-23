<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Survey;
use App\Models\SurveyRespondent;
use App\Models\User;
use App\Services\BackupException;
use App\Services\BackupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/** Chiffrement facultatif des sauvegardes et effacement des anciennes données (base réelle sur disque, jamais celle du poste). */
class BackupPrivacyTest extends FileDbTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcm-priv-'.bin2hex(random_bytes(4));
        config(['qcm.backup_dir' => $this->dir]);
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function person(string $nom, \DateTimeInterface $at): int
    {
        return DB::table('participants')->insertGetId(['key' => $nom.'|X', 'nom' => $nom, 'prenom' => 'X', 'created_at' => $at, 'updated_at' => $at]);
    }

    public function test_une_sauvegarde_chiffree_est_illisible_sans_le_mot_de_passe(): void
    {
        $backups = app(BackupService::class);
        $this->person('SECRET', now());
        $backups->setPassword('motdepasse-1');
        $info = $backups->create('manuelle');

        $this->assertTrue($info['encrypted']);
        $this->assertStringNotContainsString('motdepasse-1', (string) Setting::get('backup.password'));

        $zip = new ZipArchive;
        $zip->open($info['path']);
        $this->assertFalse(@$zip->getFromName('database.sqlite'));
        $zip->setPassword('mauvais-mot');
        $this->assertFalse(@$zip->getFromName('database.sqlite'));
        $zip->close();

        // Sur ce poste le mot de passe est connu ; ailleurs (ou après changement) il faut le saisir.
        $this->assertSame('qcm', $backups->verify($info['path'])['app']);
        $backups->setPassword('un-autre-mot');
        $this->assertSame('qcm', $backups->verify($info['path'], null, 'motdepasse-1')['app']);
        $this->expectException(BackupException::class);
        $backups->verify($info['path']);
    }

    public function test_la_restauration_d_une_archive_chiffree_garde_le_mot_de_passe_du_poste(): void
    {
        $backups = app(BackupService::class);
        $this->person('AVANT', now());
        $backups->setPassword('motdepasse-1');
        $info = $backups->create('manuelle');
        DB::table('participants')->delete();
        $backups->setPassword('motdepasse-2');

        $backups->restore($info['name'], 'motdepasse-1');

        $this->assertSame(1, DB::table('participants')->where('nom', 'AVANT')->count());
        $this->assertTrue($backups->create('manuelle')['encrypted']);
        $zip = new ZipArchive;
        $zip->open($this->dir.DIRECTORY_SEPARATOR.Setting::get('backup.last_file'));
        $zip->setPassword('motdepasse-2');
        $this->assertNotFalse($zip->getFromName('database.sqlite'));
        $zip->close();
    }

    public function test_un_mot_de_passe_illisible_bloque_la_sauvegarde_au_lieu_d_ecrire_en_clair(): void
    {
        Setting::set('backup.password', 'chiffré-avec-une-autre-clé');

        try {
            app(BackupService::class)->create('manuelle');
            $this->fail('Une sauvegarde a été créée.');
        } catch (BackupException) {
            $this->assertSame([], glob($this->dir.DIRECTORY_SEPARATOR.'qcm-*.zip') ?: []);
        }
    }

    public function test_la_purge_efface_les_anciennes_donnees_et_elles_seules_apres_confirmation(): void
    {
        $old = now()->subMonths(14);
        $gone = $this->person('ANCIEN', $old);
        $kept = $this->person('RECENT', $old);   // créé il y a longtemps mais encore actif
        $attempt = fn (?int $who, \DateTimeInterface $at, string $token) => DB::table('attempts')->insert([
            'token' => $token, 'participant_id' => $who, 'type' => 'normale', 'number' => 1, 'started_at' => $at, 'deadline_at' => $at,
            'status' => 'termine', 'total' => 1, 'limit_min' => 20, 'created_at' => $at, 'updated_at' => $at,
        ]);
        $attempt($gone, $old, str_repeat('a', 26));
        $attempt($kept, now(), str_repeat('b', 26));
        $attempt(null, $old, str_repeat('c', 26));
        $attempt(null, now(), str_repeat('d', 26));
        $survey = Survey::create(['title' => 'Ancien', 'status' => Survey::CLOSED, 'closed_at' => $old]);
        SurveyRespondent::create(['survey_id' => $survey->id, 'device_hash' => str_repeat('e', 64), 'first_name' => 'Awa']);

        $this->actingAs(User::factory()->create());
        $this->get('/admin/backups?purge=12')->assertOk()->assertSee('1 candidat(s)')->assertSee('1 entraînement(s)')->assertSee('1 participation(s)');

        $this->post('/admin/backups/purge', ['months' => 12, 'confirm' => 'oui'])->assertRedirect();
        $this->assertSame(2, DB::table('participants')->count());

        $this->post('/admin/backups/purge', ['months' => 12, 'confirm' => 'PURGER'])->assertRedirect();

        $this->assertSame(['RECENT'], DB::table('participants')->pluck('nom')->all());
        $this->assertSame(2, DB::table('attempts')->count());
        $this->assertSame(0, DB::table('survey_respondents')->count());
        $this->assertSame(1, DB::table('surveys')->count());
        $this->assertNotEmpty(glob($this->dir.DIRECTORY_SEPARATOR.'qcm-*-avant-purge.zip'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'data_purged')->count());
    }

    public function test_la_purge_et_le_mot_de_passe_sont_reserves_aux_formateurs_connectes(): void
    {
        $this->post('/admin/backups/purge', ['months' => 12, 'confirm' => 'PURGER'])->assertRedirect('/admin/login');
        $this->post('/admin/backups/password', ['disable' => 1])->assertRedirect('/admin/login');
    }
}
