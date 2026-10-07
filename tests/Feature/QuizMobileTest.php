<?php

namespace Tests\Feature;

use App\Models\Attempt;

/** Garde-fous contre les taps involontaires : structure de la page du quiz. */
class QuizMobileTest extends QcmTestCase
{
    public function test_quiz_page_has_touch_guards_and_a_two_step_finish_on_mobile(): void
    {
        $this->startAttempt();
        $html = $this->get(route('attempt.show', Attempt::firstOrFail()->token))->assertOk()->getContent();

        $this->assertStringContainsString('qcm-touch', $html);                        // touch-action / pas de sélection (CSS)
        $this->assertStringContainsString('Relire avant de terminer', $html);         // dernière question, mobile
        $this->assertStringContainsString('undoAnswer()', $html);                     // annulation d'un changement de réponse
        $this->assertStringContainsString('openConfirm()', $html);                    // fin de test via la confirmation protégée
        $this->assertStringNotContainsString('@click="confirm = true"', $html);       // plus d'ouverture directe, sans protection
        $this->assertStringContainsString('confirmWait > 0', $html);                  // « Valider définitivement » différé
    }
}
