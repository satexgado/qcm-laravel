<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Journal d'audit des actions sensibles du formateur (comptes, réouvertures, imports, restaurations…).
        // Pas de clé étrangère : l'historique doit survivre à la suppression d'un compte (on garde le nom).
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_name', 120)->nullable();
            $t->string('action', 40)->index();
            $t->string('subject', 160)->nullable();
            $t->text('details')->nullable();     // JSON
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('last_login_at');
        });
        Schema::dropIfExists('audit_logs');
    }
};
