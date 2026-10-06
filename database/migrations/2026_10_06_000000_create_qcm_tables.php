<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('themes', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->unsignedSmallInteger('position')->default(0);
        });

        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->string('code', 10)->unique();
            $t->foreignId('theme_id')->constrained()->cascadeOnDelete();
            $t->string('type', 1); // u | m | v
            $t->text('text');
            $t->text('explanation')->nullable();
            $t->text('source')->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->timestamps();
        });

        Schema::create('question_options', function (Blueprint $t) {
            $t->id();
            $t->foreignId('question_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->text('label');
            $t->boolean('is_correct')->default(false);
            $t->index('question_id');
        });

        Schema::create('participants', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique(); // NOM|PRENOM normalisés
            $t->string('nom');
            $t->string('prenom');
            $t->boolean('retry_authorized')->default(false);
            $t->timestamps();
        });

        Schema::create('attempts', function (Blueprint $t) {
            $t->id();
            $t->string('token', 26)->unique();
            $t->foreignId('participant_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('number');
            $t->dateTime('started_at');
            $t->dateTime('deadline_at');
            $t->dateTime('ended_at')->nullable();
            $t->string('status', 12)->default('en_cours'); // en_cours | termine
            $t->string('submit_mode', 8)->nullable(); // manuel | auto
            $t->unsignedInteger('limit_min');
            $t->unsignedSmallInteger('current_index')->default(0);
            $t->unsignedInteger('duration_sec')->nullable();
            $t->unsignedSmallInteger('score')->nullable();
            $t->unsignedSmallInteger('total')->nullable();
            $t->unsignedSmallInteger('pct')->nullable();
            $t->unsignedSmallInteger('threshold')->nullable();
            $t->boolean('admis')->nullable();
            $t->timestamps();
            $t->index(['participant_id', 'status']);
            $t->index(['status', 'deadline_at']);
        });

        Schema::create('attempt_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_id')->constrained()->cascadeOnDelete();
            $t->foreignId('question_id')->constrained()->cascadeOnDelete();
            $t->unsignedSmallInteger('position');
            $t->json('option_order'); // ids d'options, ordre affiché
            $t->boolean('flagged')->default(false);
            $t->boolean('is_correct')->nullable(); // posé à la soumission
            $t->unique(['attempt_id', 'position']);
            $t->unique(['attempt_id', 'question_id']);
        });

        Schema::create('attempt_answers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('attempt_question_id')->constrained()->cascadeOnDelete();
            $t->foreignId('question_option_id')->constrained()->cascadeOnDelete();
            $t->unique(['attempt_question_id', 'question_option_id']);
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key')->primary();
            $t->text('value')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['settings', 'attempt_answers', 'attempt_questions', 'attempts', 'participants', 'question_options', 'questions', 'themes'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
