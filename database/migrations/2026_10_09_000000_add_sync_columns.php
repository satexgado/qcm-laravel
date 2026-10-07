<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Resynchronisation hors-ligne : « dernière écriture gagne » par question (horodatage en millisecondes).
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->unsignedBigInteger('answer_ts')->default(0);
            $t->unsignedBigInteger('flag_ts')->default(0);
        });
        // Réponses acceptées après l'échéance (délai de grâce) : affiché au formateur.
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedSmallInteger('late_sync_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->dropColumn(['answer_ts', 'flag_ts']);
        });
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropColumn('late_sync_count');
        });
    }
};