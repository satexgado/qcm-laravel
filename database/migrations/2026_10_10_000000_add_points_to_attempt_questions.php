<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Points obtenus à la question (0 à 1) : les choix multiples peuvent donner une partie du point.
        // attempts.score garde son type déclaré : SQLite y range sans problème un nombre décimal (typage dynamique).
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->double('points')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('attempt_questions', function (Blueprint $t) {
            $t->dropColumn('points');
        });
    }
};
