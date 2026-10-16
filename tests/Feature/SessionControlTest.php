<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Setting;
use App\Services\AttemptService;
use Illuminate\Support\Facades\DB;

/** Incidents pendant une session : temps supplémentaire, réouverture, fin de tous les tests, verrouillage des départs, journal. */
class SessionControlTest extends QcmTestCase
{
    private function open(string $nom = 'Sidibé', string $prenom = 'Adama'): Attempt
    {
        $this->startAttempt($nom, $prenom);

        return Attempt::latest('id')->firstOrFail();
    }

    /** Répond juste à toutes les questions « u » et « v » puis valide. */
    private function finish(Attempt $a): Attempt
    {
        foreach ($a->items()->with('question.options')->get() as $it) {
            if ($it->question->type !== 'm') {
                AttemptAnswer::create(['attempt_question_id' => $it->id, 'question_option_id' => $it->question->options->sortBy('position')->first()->id]);
            }
        }

        return app(AttemptService::class)->submit($a, 'manuel');
    }

    private function audit(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    // -------------------------------------------------------------- temps supplémentaire

    public function test_adding_time_extends_the_deadline_and_the_client_adopts_it(): void
    {
        $a = $this->open();
        $before = $a->deadline_at->copy();
        $this->actingAs($this->admin());

        $this->post(route('admin.attempts.time', $a), ['minutes' => 5])->assertSessionHasNoErrors();
        $a->refresh();
        $this->assertSame(300, $a->deadline_at->diffInSeconds($before, true) | 0);
        $this->assertSame(5, $a->extra_minutes);
        $this->assertSame(1, $this->audit('time_added'));

        $this->post(route('admin.attempts.time', $a), ['minutes' => 10]);
        $this->assertSame(15, $a->fresh()->extra_minutes, 'cumul');

        // Le navigateur du candidat adopte la nouvelle échéance au prochain battement de cœur.
        $r = $this->putJson(route('attempt.sync', $a->token), ['ops' => [], 'pos' => null])->assertOk();
        $this->assertSame($a->fresh()->deadline_at->getTimestampMs(), $r->json('deadline'));
    }

    public function test_time_limits_and_closed_tests(): void
    {
        $a = $this->open();
        $this->actingAs($this->admin());
        $this->post(route('admin.attempts.time', $a), ['minutes' => 0])->assertSessionHasErrors('minutes');
        $this->post(route('admin.attempts.time', $a), ['minutes' => 121])->assertSessionHasErrors('minutes');
        $this->post(route('admin.attempts.time', $a), ['minutes' => 'abc'])->assertSessionHasErrors('minutes');
        $this->assertSame(0, $a->fresh()->extra_minutes);

        // Temps et délai de grâce écoulés : refusé (le test va être terminé automatiquement)
        $a->update(['deadline_at' => now()->subMinutes(10)]);
        $this->post(route('admin.attempts.time', $a), ['minutes' => 5])->assertSessionHas('status', fn ($m) => str_contains($m, 'déjà écoulé'));
        $this->assertSame(0, $a->fresh()->extra_minutes);

        // Test terminé : refusé
        $done = $this->finish($this->open('Diallo', 'Fatou'));
        $this->post(route('admin.attempts.time', $done), ['minutes' => 5])->assertSessionHas('status', fn ($m) => str_contains($m, 'déjà terminé'));
    }

    public function test_time_for_everyone_only_touches_running_tests(): void
    {
        $a = $this->open('A', 'Un');
        $b = $this->open('B', 'Deux');
        $done = $this->finish($this->open('C', 'Trois'));
        $doneEnd = $done->deadline_at->copy();
        $this->actingAs($this->admin());

        $this->post(route('admin.session.time'), ['minutes' => 7])->assertSessionHas('status', fn ($m) => str_contains($m, '2 test(s)'));
        $this->assertSame(7, $a->fresh()->extra_minutes);
        $this->assertSame(7, $b->fresh()->extra_minutes);
        $this->assertSame(0, $done->fresh()->extra_minutes);
        $this->assertTrue($doneEnd->equalTo($done->fresh()->deadline_at));
        $this->assertSame(1, $this->audit('time_added'));
    }

    // -------------------------------------------------------------- réouverture

    public function test_reopen_restores_the_test_keeps_the_answers_and_rescoring_is_identical(): void
    {
        $a = $this->finish($this->open());
        $score = $a->score;
        $answers = AttemptAnswer::count();
        DB::table('attempt_events')->insert(['attempt_id' => $a->id, 'kind' => 'leave', 'src' => 'vis', 'at_ms' => $a->started_at->getTimestampMs() + 1000]);
        $this->actingAs($this->admin());

        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 8])->assertRedirect(route('admin.results.show', $a));
        $a->refresh();
        $this->assertSame(Attempt::OPEN, $a->status);
        $this->assertNull($a->score);
        $this->assertNull($a->admis);
        $this->assertNull($a->ended_at);
        $this->assertNull($a->submit_mode);
        $this->assertSame(0, $a->items()->whereNotNull('points')->count());
        $this->assertEqualsWithDelta(8 * 60, now()->diffInSeconds($a->deadline_at, false), 5);
        $this->assertSame($answers, AttemptAnswer::count(), 'les réponses sont conservées');
        $this->assertSame(1, DB::table('attempt_events')->where('attempt_id', $a->id)->count(), 'le journal des sorties aussi');
        $this->assertSame(1, $this->audit('attempt_reopened'));

        $again = app(AttemptService::class)->submit($a, 'manuel');   // nouvelle validation
        $this->assertEquals($score, $again->score);
        $this->assertSame(Attempt::DONE, $again->status);
    }

    public function test_reopen_window_and_limits(): void
    {
        $a = $this->finish($this->open());
        $this->actingAs($this->admin());

        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 0])->assertSessionHasErrors('minutes');
        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 61])->assertSessionHasErrors('minutes');

        $a->update(['ended_at' => now()->subMinutes(45)]);                      // fenêtre par défaut : 30 min
        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 5])->assertSessionHas('status', fn ($m) => str_contains($m, 'ne peut plus être rouvert'));
        $this->assertSame(Attempt::DONE, $a->fresh()->status);

        Setting::set('reopen_window_minutes', '60');                            // fenêtre élargie : maintenant possible
        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 5]);
        $this->assertSame(Attempt::OPEN, $a->fresh()->status);

        $b = $this->finish($this->open('Autre', 'Candidat'));
        Setting::set('reopen_window_minutes', '0');                             // désactivée
        $this->post(route('admin.attempts.reopen', $b), ['minutes' => 5])->assertSessionHas('status', fn ($m) => str_contains($m, 'désactivée'));

        $open = $this->open('Encore', 'Ouvert');                                // un test en cours ne se « rouvre » pas
        Setting::set('reopen_window_minutes', '30');
        $this->post(route('admin.attempts.reopen', $open), ['minutes' => 5])->assertSessionHas('status');
        $this->assertSame(Attempt::OPEN, $open->fresh()->status);
    }

    public function test_the_candidate_page_comes_back_to_the_quiz_after_a_reopen(): void
    {
        $a = $this->finish($this->open());
        $r = $this->getJson(route('attempt.status', $a->token))->assertOk();
        $this->assertSame('termine', $r->json('status'));
        $this->assertEmpty($r->headers->getCookies(), 'statut seul : ni session ni cookie');
        $this->get(route('attempt.result', $a->token))->assertOk()->assertSee('serez ramené automatiquement')->assertSee(str_replace('/', '\/', 'attempt/'.$a->token.'/status'), false);

        $this->actingAs($this->admin());
        $this->post(route('admin.attempts.reopen', $a), ['minutes' => 5]);
        $this->assertSame('en_cours', $this->getJson(route('attempt.status', $a->token))->json('status'));
        $this->get(route('attempt.result', $a->token))->assertRedirect(route('attempt.show', $a->token));
        $this->getJson('/attempt/01ZZZZZZZZZZZZZZZZZZZZZZZZ/status')->assertNotFound();
    }

    // -------------------------------------------------------------- terminer tous les tests

    public function test_close_all_scores_like_a_normal_submission(): void
    {
        $a = $this->open('A', 'Un');
        $b = $this->open('B', 'Deux');
        $done = $this->finish($this->open('C', 'Trois'));
        $doneScore = $done->score;
        // une question « m » à moitié juste dans l'un des tests : le partiel doit compter
        $m = $a->items()->with('question.options')->get()->first(fn ($i) => $i->question->type === 'm');
        AttemptAnswer::create(['attempt_question_id' => $m->id, 'question_option_id' => $m->question->options->sortBy('position')->first()->id]);
        $this->actingAs($this->admin());

        $this->post(route('admin.session.close'))->assertSessionHas('status', fn ($x) => str_contains($x, '2 test(s)'));

        $a->refresh();
        $this->assertSame(Attempt::DONE, $a->status);
        $this->assertSame('admin', $a->submit_mode);
        $this->assertSame('Terminée par le formateur', $a->modeLabel());
        $this->assertEquals(0.5, $a->items()->where('id', $m->id)->value('points'));
        $this->assertEquals(0.5, $a->score);
        $this->assertSame(Attempt::DONE, $b->fresh()->status);
        $this->assertEquals($doneScore, $done->fresh()->score, 'un test déjà terminé ne change pas');
        $this->assertSame(1, $this->audit('attempts_closed'));
    }

    // -------------------------------------------------------------- verrouillage des départs

    public function test_locking_blocks_new_starts_but_not_running_tests_or_resumes(): void
    {
        $inv = $this->invite('Verrou', 'Test');
        $running = $this->invite('Courant', 'Test');
        $this->startEvaluation($running->code);                     // un test en cours avant le verrouillage
        $this->actingAs($this->admin());
        $this->post(route('admin.session.lock'), ['locked' => '1'])->assertRedirect();
        $this->assertTrue(Setting::startsLocked());
        $this->assertSame(1, $this->audit('starts_locked'));
        auth()->logout();
        $this->flushSession();

        // nouveaux départs refusés : évaluation, entraînement, lien personnel
        $this->post('/evaluation', ['code' => $inv->code])->assertSessionHasErrors('code');
        $this->assertSame(0, Attempt::where('invitation_id', $inv->id)->count());
        $training = Attempt::where('type', 'entrainement')->count();
        $this->post('/entrainement')->assertSessionHasErrors('training');
        $this->assertSame($training, Attempt::where('type', 'entrainement')->count());
        $this->get('/e/'.$inv->code)->assertOk()->assertSee('départs sont verrouillés')->assertDontSee('Commencer');
        $this->get('/')->assertOk()->assertSee('départs sont verrouillés');

        // reprise d'un test déjà en cours : autorisée ; le quiz en cours continue
        $this->post('/evaluation', ['code' => $running->code])->assertRedirect();
        $att = Attempt::where('invitation_id', $running->id)->firstOrFail();
        $this->putJson(route('attempt.sync', $att->token), ['ops' => [], 'pos' => null])->assertOk();
        $this->get('/e/'.$running->code)->assertOk()->assertSee('Reprendre');

        // déverrouillage
        $this->actingAs($this->admin());
        $this->post(route('admin.session.lock'), ['locked' => '0']);
        $this->assertFalse(Setting::startsLocked());
        $this->assertSame(1, $this->audit('starts_unlocked'));
        auth()->logout();
        $this->flushSession();
        $this->post('/evaluation', ['code' => $inv->code])->assertRedirect();
    }

    // -------------------------------------------------------------- écrans, journal, accès

    public function test_trainer_screens_show_the_right_actions(): void
    {
        $open = $this->open('Ouvert', 'Test');
        $done = $this->finish($this->open('Termine', 'Test'));
        $this->actingAs($this->admin());

        $this->get('/admin/results')->assertOk()->assertSee('Session en cours')->assertSee('Terminer tous les tests')->assertSee('Verrouiller les nouveaux départs');
        $this->get(route('admin.results.show', $open))->assertOk()->assertSee('Ajouter du temps à ce test')->assertSee('+5 min');
        $this->get(route('admin.results.show', $done))->assertOk()->assertSee('Rouvrir le test')->assertSee('possible jusqu');

        $done->update(['ended_at' => now()->subHour()]);
        $this->get(route('admin.results.show', $done))->assertOk()->assertSee('Réouverture impossible');
    }

    public function test_the_journal_lists_actions_and_can_be_filtered(): void
    {
        $a = $this->open();
        $this->actingAs($this->admin());
        $this->post(route('admin.attempts.time', $a), ['minutes' => 5]);
        $this->post(route('admin.session.lock'), ['locked' => '1']);

        $this->get('/admin/journal')->assertOk()->assertSee('Temps ajouté')->assertSee('Départs verrouillés')->assertSee('minutes : 5');
        $this->get('/admin/journal?action=time_added')->assertOk()->assertSee('font-bold">Temps ajouté', false)->assertDontSee('font-bold">Départs verrouillés', false);
        $this->get('/admin/journal?action=inconnue')->assertOk();
    }

    public function test_settings_for_the_reopen_window(): void
    {
        $this->assertSame(30, Setting::reopenWindowMinutes());
        $this->actingAs($this->admin());
        $this->get('/admin/settings')->assertOk()->assertSee('Réouverture d');
        $base = ['title' => 'T', 'types' => [
            'entrainement' => ['questions' => 10, 'duration' => 15, 'threshold' => 50],
            'normale' => ['questions' => 20, 'duration' => 30, 'threshold' => 60],
            'approfondie' => ['questions' => 30, 'duration' => 40, 'threshold' => 70],
        ]];
        $this->post('/admin/settings', $base + ['reopen_window_minutes' => 999])->assertSessionHasErrors('reopen_window_minutes');
        $this->post('/admin/settings', $base + ['reopen_window_minutes' => 90])->assertSessionHasNoErrors();
        $this->assertSame(90, Setting::reopenWindowMinutes());
    }

    public function test_all_session_actions_need_the_admin_on_the_server_pc(): void
    {
        $a = $this->open();
        $routes = [['post', route('admin.attempts.time', $a), ['minutes' => 5]], ['post', route('admin.attempts.reopen', $a), ['minutes' => 5]],
            ['post', route('admin.session.time'), ['minutes' => 5]], ['post', route('admin.session.close'), []], ['post', route('admin.session.lock'), ['locked' => 1]], ['get', route('admin.journal'), []]];

        foreach ($routes as [$verb, $url, $data]) {
            $this->{$verb}($url, $data)->assertRedirect(route('admin.login'));
        }
        $this->actingAs($this->admin());
        foreach ($routes as [$verb, $url, $data]) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->{$verb}($url, $data)->assertForbidden();
        }
        $this->assertSame(0, $a->fresh()->extra_minutes);
        $this->assertFalse(Setting::startsLocked());
    }
}
