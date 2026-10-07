<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Les tentatives existantes deviennent des « Évaluation normale ».
        Schema::table('attempts', function (Blueprint $t) {
            $t->string('type', 16)->default('normale')->after('participant_id')->index();
        });

        // Autorisation de nouvelle tentative : désormais par type de test.
        Schema::create('retry_authorizations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->string('type', 16);
            $t->unique(['participant_id', 'type']);
        });

        // Reprise des données : ancienne autorisation globale → autorisation « normale ».
        foreach (DB::table('participants')->where('retry_authorized', true)->pluck('id') as $pid) {
            DB::table('retry_authorizations')->insert(['participant_id' => $pid, 'type' => 'normale']);
        }
        Schema::table('participants', function (Blueprint $t) {
            $t->dropColumn('retry_authorized');
        });

        // Anciens réglages globaux → réglages du type « normale ».
        foreach (['questions_count' => 'questions', 'duration_min' => 'duration', 'threshold' => 'threshold'] as $old => $param) {
            $value = DB::table('settings')->where('key', $old)->value('value');
            if ($value !== null) {
                DB::table('settings')->updateOrInsert(['key' => "type.normale.{$param}"], ['value' => $value]);
            }
            DB::table('settings')->where('key', $old)->delete();
        }

        // Les réglages sont mis en cache (Setting::get) : sans cela, les anciennes clés resteraient servies après la migration.
        Cache::forget('qcm.settings');
    }

    public function down(): void
    {
        Schema::table('participants', function (Blueprint $t) {
            $t->boolean('retry_authorized')->default(false);
        });
        foreach (DB::table('retry_authorizations')->where('type', 'normale')->pluck('participant_id') as $pid) {
            DB::table('participants')->where('id', $pid)->update(['retry_authorized' => true]);
        }
        Schema::dropIfExists('retry_authorizations');
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropIndex(['type']);
            $t->dropColumn('type');
        });
        Cache::forget('qcm.settings');
    }
};
