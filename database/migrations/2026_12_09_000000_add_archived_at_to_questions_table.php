<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Archivage des questions : une question déjà posée ne peut pas être supprimée (cela effacerait l'historique des candidats),
 * mais on peut la retirer de la banque. Archivée = hors tirage, cachée par défaut, historique conservé, restaurable.
 * Règle : une question archivée n'est JAMAIS active (is_active = 0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $t) {
            $t->timestamp('archived_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $t) {
            $t->dropIndex(['archived_at']);
            $t->dropColumn('archived_at');
        });
    }
};
