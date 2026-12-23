<?php

namespace App\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Journal d'audit : qui a fait quoi, quand, depuis quelle adresse. Ne doit JAMAIS faire échouer l'action qu'il note.
 * N'enregistre aucun mot de passe ni contenu sensible : seulement des faits (compte concerné, durée ajoutée, nombre de lignes…).
 */
class Audit
{
    /** Actions connues et leur libellé (page « Journal »). */
    public const LABELS = [
        'account_created' => 'Compte créé', 'account_deleted' => 'Compte supprimé', 'password_changed' => 'Mot de passe changé',
        'password_reset' => 'Mot de passe réinitialisé', 'time_added' => 'Temps ajouté', 'attempt_reopened' => 'Test rouvert',
        'attempts_closed' => 'Tests terminés', 'starts_locked' => 'Départs verrouillés', 'starts_unlocked' => 'Départs déverrouillés',
        'bank_import' => 'Import de questions', 'data_purged' => 'Anciennes données effacées', 'backup_password' => 'Chiffrement des sauvegardes', 'backup_restored' => 'Sauvegarde restaurée', 'login' => 'Connexion',
        'participant_renamed' => 'Candidat renommé',
        'theme_renamed' => 'Thème renommé', 'theme_merged' => 'Thèmes fusionnés', 'theme_deleted' => 'Thème supprimé',
        'questions_deleted' => 'Questions supprimées', 'questions_archived' => 'Questions archivées', 'questions_restored' => 'Questions restaurées',
        'questions_moved' => 'Questions déplacées', 'question_replaced' => 'Question remplacée',
        'survey_created' => 'Sondage créé', 'survey_updated' => 'Sondage modifié', 'survey_opened' => 'Sondage ouvert', 'survey_closed' => 'Sondage fermé',
        'survey_archived' => 'Sondage archivé', 'survey_restored' => 'Sondage restauré', 'survey_deleted' => 'Sondage supprimé', 'survey_duplicated' => 'Sondage dupliqué',
        'survey_live_started' => 'Session en direct démarrée', 'survey_live_ended' => 'Session en direct terminée', 'survey_response_hidden' => 'Réponse masquée',
        'qa_moderated' => 'Question du public modérée', 'survey_words_updated' => 'Mots masqués modifiés',
    ];

    public static function log(string $action, ?string $subject = null, array $details = []): void
    {
        try {
            $user = Auth::user();
            DB::table('audit_logs')->insert([
                'user_id' => $user?->id, 'user_name' => $user ? mb_substr((string) $user->name, 0, 120) : null,
                'action' => mb_substr($action, 0, 40), 'subject' => $subject !== null ? mb_substr($subject, 0, 160) : null,
                'details' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                'ip' => request()?->ip(), 'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Audit : écriture impossible ('.$e->getMessage().')');
        }
    }
}
