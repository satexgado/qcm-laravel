<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Même alphabet que App\Services\InvitationService (sans caractères ambigus : pas de 0/O/1/I/L).
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $t) {
            $t->id();
            $t->string('code', 11)->unique(); // XXXXX-XXXXX
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->string('type', 16);
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('revoked_at')->nullable();
            $t->timestamps();
            $t->index(['participant_id', 'type']);
        });

        // L'entraînement est anonyme : une tentative peut ne pas avoir de participant.
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedBigInteger('participant_id')->nullable()->change();
        });
        Schema::table('attempts', function (Blueprint $t) {
            $t->foreignId('invitation_id')->nullable()->unique()->constrained()->nullOnDelete();
        });

        // Reprise des données : chaque ancienne autorisation de nouvelle tentative devient une convocation en attente.
        $used = [];
        foreach (DB::table('retry_authorizations')->get() as $row) {
            do {
                $code = $this->code();
            } while (isset($used[$code]) || DB::table('invitations')->where('code', $code)->exists());
            $used[$code] = true;
            DB::table('invitations')->insert([
                'code' => $code, 'participant_id' => $row->participant_id, 'type' => $row->type,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        Schema::dropIfExists('retry_authorizations');

        // Le code d'accès global n'existe plus.
        DB::table('settings')->where('key', 'access_code')->delete();
        Cache::forget('qcm.settings'); // les réglages sont mis en cache : évite de servir l'ancien code
    }

    public function down(): void
    {
        Schema::create('retry_authorizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->string('type', 16);
            $t->unique(['participant_id', 'type']);
        });
        // Les convocations en attente redeviennent des autorisations de nouvelle tentative.
        foreach (DB::table('invitations')->whereNull('revoked_at')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('attempts')->whereColumn('attempts.invitation_id', 'invitations.id'))->get() as $row) {
            DB::table('retry_authorizations')->updateOrInsert(['participant_id' => $row->participant_id, 'type' => $row->type]);
        }
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('invitation_id');
        });
        Schema::dropIfExists('invitations');
        Cache::forget('qcm.settings');
    }

    private function code(): string
    {
        $c = '';
        for ($i = 0; $i < 10; $i++) {
            $c .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($c, 0, 5).'-'.substr($c, 5);
    }
};
