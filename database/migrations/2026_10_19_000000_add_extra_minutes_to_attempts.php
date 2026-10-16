<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Minutes ajoutées par le formateur à ce test (cumul, pour mémoire ; l'échéance réelle est deadline_at).
        Schema::table('attempts', function (Blueprint $t) {
            $t->unsignedSmallInteger('extra_minutes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('attempts', function (Blueprint $t) {
            $t->dropColumn('extra_minutes');
        });
    }
};
