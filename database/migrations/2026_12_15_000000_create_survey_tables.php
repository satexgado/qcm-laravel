<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module « Sondages » : questionnaires rapides et sessions en direct avec Q&R.
 * Tables NOUVELLES uniquement : aucune table du QCM n'est touchée. Les suppressions en cascade restent à l'intérieur d'un sondage.
 *
 * Identité d'un participant : un jeton aléatoire gardé sur son appareil ; seule son empreinte SHA-256 est stockée (jamais le jeton).
 * Les unicités (une réponse par question et par appareil, un vote par appareil) sont garanties par la base, pas seulement par le code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('surveys', function (Blueprint $t) {
            $t->id();
            $t->string('title', 160);
            $t->text('description')->nullable();
            $t->string('join_code', 6)->unique();
            $t->string('mode', 20)->default('questionnaire');          // questionnaire | direct
            $t->string('status', 20)->default('brouillon');            // brouillon | ouvert | ferme
            $t->string('anonymity', 20)->default('anonyme');           // anonyme | prenom | nom
            $t->string('results_policy', 20)->default('animateur');    // animateur | apres_reponse | jamais
            $t->boolean('qa_enabled')->default(false);
            $t->string('qa_moderation', 20)->default('directe');       // directe | pre
            $t->boolean('qa_locked')->default(false);                  // plus de nouvelles questions ni de votes
            $t->boolean('device_limit')->default(true);                // limite les participations par adresse réseau
            $t->unsignedBigInteger('current_item_id')->nullable();     // question en cours (mode direct)
            $t->unsignedInteger('state_rev')->default(0);              // +1 à chaque action de l'animateur (jamais par un participant)
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamp('archived_at')->nullable()->index();
            $t->timestamps();
            $t->index(['status', 'mode']);
        });

        Schema::create('survey_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->string('type', 20);                                    // choix_unique | choix_multiple | echelle | texte | nuage
            $t->text('text');
            $t->string('help', 255)->nullable();
            $t->boolean('required')->default(false);
            $t->json('config')->nullable();                            // max_choices, libellés de l'échelle, longueur maximale…
            $t->string('status', 20)->default('attente');              // attente | ouverte | fermee (mode direct)
            $t->boolean('results_shown')->default(false);              // l'animateur a affiché les résultats
            $t->timestamp('opened_at')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['survey_id', 'position']);
        });

        Schema::create('survey_item_options', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('survey_items')->cascadeOnDelete();
            $t->unsignedInteger('position');
            $t->string('label', 200);
            $t->unique(['item_id', 'position']);
        });

        Schema::create('survey_respondents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $t->char('device_hash', 64);                               // SHA-256 du jeton de l'appareil
            $t->char('ip_hash', 64)->nullable();                       // empreinte de l'adresse réseau (jamais l'adresse), propre au sondage
            $t->string('first_name', 80)->nullable();
            $t->string('last_name', 80)->nullable();
            $t->timestamp('completed_at')->nullable();                 // questionnaire terminé
            $t->timestamps();
            $t->unique(['survey_id', 'device_hash']);
            $t->index(['survey_id', 'ip_hash']);
        });

        Schema::create('survey_responses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('survey_items')->cascadeOnDelete();
            $t->foreignId('respondent_id')->constrained('survey_respondents')->cascadeOnDelete();
            $t->boolean('hidden')->default(false);                     // texte libre masqué par l'animateur
            $t->timestamps();
            $t->unique(['item_id', 'respondent_id']);
            $t->index('respondent_id');
        });

        Schema::create('survey_response_values', function (Blueprint $t) {
            $t->id();
            $t->foreignId('response_id')->constrained('survey_responses')->cascadeOnDelete();
            $t->foreignId('option_id')->nullable()->constrained('survey_item_options')->cascadeOnDelete();
            $t->smallInteger('number')->nullable();                    // valeur d'une échelle
            $t->string('text', 500)->nullable();                       // texte libre ou mot du nuage
            $t->string('text_key', 120)->nullable();                   // forme normalisée (minuscules, sans accents) pour regrouper le nuage
            $t->index('response_id');
            $t->index('option_id');
            $t->index('text_key');
            $t->unique(['response_id', 'option_id']);
        });

        Schema::create('qa_questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('survey_id')->constrained()->cascadeOnDelete();
            $t->foreignId('respondent_id')->nullable()->constrained('survey_respondents')->nullOnDelete();
            $t->string('author_name', 120)->nullable();                // null = anonyme
            $t->string('text', 500);
            $t->string('status', 20)->default('publiee');              // en_attente | publiee | masquee | repondue
            $t->boolean('on_screen')->default(false);                  // affichée sur la projection (une seule à la fois)
            $t->unsignedInteger('votes_count')->default(0);            // tenu dans la même transaction que le vote
            $t->timestamp('answered_at')->nullable();
            $t->timestamps();
            $t->index(['survey_id', 'status', 'votes_count']);
        });
        // Une seule question à l'écran par sondage : garanti par la base (index unique partiel).
        DB::statement('CREATE UNIQUE INDEX qa_questions_one_on_screen ON qa_questions (survey_id) WHERE on_screen = 1');

        Schema::create('qa_votes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('qa_question_id')->constrained('qa_questions')->cascadeOnDelete();
            $t->foreignId('respondent_id')->constrained('survey_respondents')->cascadeOnDelete();
            $t->timestamp('created_at')->nullable();
            $t->unique(['qa_question_id', 'respondent_id']);
            $t->index('respondent_id');
        });
    }

    public function down(): void
    {
        foreach (['qa_votes', 'qa_questions', 'survey_response_values', 'survey_responses', 'survey_respondents', 'survey_item_options', 'survey_items', 'surveys'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
