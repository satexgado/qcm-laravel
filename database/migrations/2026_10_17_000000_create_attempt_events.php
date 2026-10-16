<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Journal des sorties de la page pendant un test. L'unicité (tentative, type, instant) rend le renvoi d'un même
        // événement (coupure Wi-Fi, nouvel essai) sans effet.
        Schema::create('attempt_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 8);               // leave | return
            $t->string('src', 12)->nullable();   // vis | blur | hide | load | focus
            $t->unsignedBigInteger('at_ms');
            $t->unique(['attempt_id', 'kind', 'at_ms']);
        });

        // Résumé figé à la validation (listes, tris et exports sans requête lourde).
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedSmallInteger('leave_count')->default(0);
            $t->unsignedInteger('away_seconds')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropColumn(['leave_count', 'away_seconds']);
        });
        Schema::dropIfExists('attempt_events');
    }
};
