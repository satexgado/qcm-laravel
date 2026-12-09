<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\Question;
use App\Models\Theme;
use App\Services\BackupService;
use App\Services\QuestionPicker;

/** Gestion de la banque : archivage, suppression avec aperçu d'impact, thèmes (renommer, fusionner, supprimer), déplacement, copie, nouvelle version. */
class BankManagementTest extends QcmTestCase
{
    private object $backupSpy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->backupSpy = new class extends BackupService {
            public array $reasons = [];

            public function create(string $reason = 'manuelle'): ?array
            {
                $this->reasons[] = $reason;

                return [];
            }
        };
        $this->app->instance(BackupService::class, $this->backupSpy);
        $this->actingAs($this->admin());
    }

    /** Une question déjà posée (tentative en cours). */
    private function asked(): Question
    {
        $this->startAttempt();

        return Attempt::firstOrFail()->items()->with('question')->orderBy('position')->get()->map->question->first(fn ($q) => $q->type !== 'v');
    }

    private function neverAsked(): Question
    {
        return Question::whereNotExists(fn ($s) => $s->from('attempt_questions')->whereColumn('attempt_questions.question_id', 'questions.id'))->firstOrFail();
    }

    // ------------------------------------------------------------ archivage

    public function test_archiving_removes_from_bank_and_draw_but_keeps_history(): void
    {
        $q = $this->asked();
        $this->post('/admin/bank/archive', ['ids' => [$q->id]])->assertRedirect();

        $q->refresh();
        $this->assertTrue($q->isArchived());
        $this->assertFalse($q->is_active, 'une archivée n\'est jamais active');
        $this->assertSame(1, \DB::table('attempt_questions')->where('question_id', $q->id)->count(), 'historique conservé');
        $this->assertNotContains($q->id, app(QuestionPicker::class)->pick(100)->pluck('id')->all(), "une archivée n'est jamais tirée");

        $this->get('/admin/bank?q='.$q->code)->assertOk()->assertDontSee($q->text);
        $this->get('/admin/bank?vue=archive')->assertOk()->assertSee($q->code);
    }

    public function test_an_archived_question_cannot_be_reactivated_in_bulk_or_by_toggle(): void
    {
        $q = $this->neverAsked();
        $this->post('/admin/bank/archive', ['ids' => [$q->id]]);

        $this->post('/admin/bank/bulk', ['scope' => 'all', 'on' => 1]);
        $this->assertFalse($q->fresh()->is_active);
        $this->post("/admin/bank/{$q->id}/toggle")->assertSessionHas('status');
        $this->assertFalse($q->fresh()->is_active);
    }

    public function test_restoring_puts_it_back_in_the_bank_deactivated(): void
    {
        $q = $this->neverAsked();
        $this->post('/admin/bank/archive', ['ids' => [$q->id]]);
        $this->post('/admin/bank/archive', ['ids' => [$q->id], 'restore' => 1]);

        $q->refresh();
        $this->assertFalse($q->isArchived());
        $this->assertFalse($q->is_active);
    }

    public function test_the_excel_export_leaves_out_archived_questions(): void
    {
        $q = $this->neverAsked();
        $this->post('/admin/bank/archive', ['ids' => [$q->id]]);

        $rows = (new \App\Exports\QuestionBankExport())->sheets()[0]->array();
        $this->assertCount(32, $rows, "1 ligne d'en-tête + 31 questions (une archivée en moins)");
        $this->assertNotContains($q->code, array_column($rows, 0));
    }

    // ------------------------------------------------------------ suppression de questions

    public function test_delete_preview_writes_nothing_and_explains(): void
    {
        $asked = $this->asked();
        $free = $this->neverAsked();
        $before = Question::count();

        $this->post('/admin/bank/preview', ['action' => 'delete_questions', 'ids' => [$asked->id, $free->id]])
            ->assertOk()->assertSee('supprimée')->assertSee('conservée')->assertSee('Archiver');
        $this->assertSame($before, Question::count());
        $this->assertSame([], $this->backupSpy->reasons);
    }

    public function test_the_modal_gets_a_fragment_then_json_on_success_and_a_fragment_on_refusal(): void
    {
        $free = Question::pluck('id')->take(25)->all();
        $h = ['X-Modal' => '1'];

        $this->post('/admin/bank/preview', ['action' => 'delete_questions', 'ids' => $free], $h)->assertOk()
            ->assertSee('Supprimer 25 questions')->assertDontSee('<html', false);
        $this->assertSame(32, Question::count());

        // mot de confirmation manquant : le fragment est renvoyé avec l'erreur, rien n'est supprimé
        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => $free], $h)->assertStatus(422)->assertSee('SUPPRIMER')->assertDontSee('<html', false);
        $this->assertSame(32, Question::count());

        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => $free, 'confirm' => 'SUPPRIMER'], $h)
            ->assertOk()->assertJson(['ok' => true])->assertJsonStructure(['redirect']);
        $this->assertSame(7, Question::count());
    }

    public function test_delete_removes_only_never_asked_questions_after_a_backup(): void
    {
        $asked = $this->asked();
        $free = $this->neverAsked();

        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => [$asked->id, $free->id]])->assertRedirect();

        $this->assertNotNull(Question::find($asked->id), 'une question déjà posée n\'est jamais supprimée');
        $this->assertNull(Question::find($free->id));
        $this->assertSame(0, \DB::table('question_options')->where('question_id', $free->id)->count());
        $this->assertContains('avant-suppression-banque', $this->backupSpy->reasons);
    }

    public function test_deleting_only_asked_questions_is_refused(): void
    {
        $asked = $this->asked();
        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => [$asked->id]])->assertStatus(422);
        $this->assertNotNull(Question::find($asked->id));
    }

    public function test_a_large_deletion_needs_the_typed_word(): void
    {
        $free = Question::pluck('id')->take(25)->all();   // aucune tentative : 25 jamais posées

        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => $free])->assertStatus(422);
        $this->assertSame(32, Question::count());

        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'ids' => $free, 'confirm' => 'SUPPRIMER'])->assertRedirect();
        $this->assertSame(7, Question::count());
    }

    public function test_delete_can_target_every_filtered_question_across_pages(): void
    {
        $theme = Theme::first();
        $n = Question::where('theme_id', $theme->id)->count();

        $this->post('/admin/bank/apply', ['action' => 'delete_questions', 'scope' => 'filtered', 'theme' => $theme->id])->assertRedirect();   // 8 < seuil : pas de mot à taper
        $this->assertSame(0, Question::where('theme_id', $theme->id)->count());
        $this->assertSame(32 - $n, Question::count());
    }

    // ------------------------------------------------------------ thèmes

    public function test_rename_theme_rejects_empty_and_duplicate_names_case_insensitively(): void
    {
        [$a, $b] = [Theme::orderBy('position')->first(), Theme::orderBy('position')->skip(1)->first()];

        $this->put("/admin/bank/themes/{$a->id}", ['name' => strtolower($b->name)])->assertSessionHas('status');
        $this->assertSame('Thème 0', $a->fresh()->name);

        $this->put("/admin/bank/themes/{$a->id}", ['name' => '  Nouveau   nom  ']);
        $this->assertSame('Nouveau nom', $a->fresh()->name);
    }

    public function test_a_theme_with_asked_questions_cannot_be_deleted(): void
    {
        $q = $this->asked();
        $this->post('/admin/bank/preview', ['action' => 'delete_theme', 'theme_id' => $q->theme_id])->assertOk()->assertSee('ne peut pas être supprimé');
        $this->post('/admin/bank/apply', ['action' => 'delete_theme', 'theme_id' => $q->theme_id, 'confirm' => 'SUPPRIMER'])->assertStatus(422);
        $this->assertNotNull(Theme::find($q->theme_id));
        $this->assertNotNull(Question::find($q->id));
    }

    public function test_an_unused_theme_is_deleted_with_its_questions_after_typing_the_word(): void
    {
        $theme = Theme::orderByDesc('position')->first();

        $this->post('/admin/bank/apply', ['action' => 'delete_theme', 'theme_id' => $theme->id])->assertStatus(422);
        $this->assertNotNull(Theme::find($theme->id));

        $this->post('/admin/bank/apply', ['action' => 'delete_theme', 'theme_id' => $theme->id, 'confirm' => 'SUPPRIMER'])->assertRedirect();
        $this->assertNull(Theme::find($theme->id));
        $this->assertSame(24, Question::count());
        $this->assertContains('avant-suppression-banque', $this->backupSpy->reasons);
    }

    public function test_merging_moves_every_question_even_asked_and_archived_ones_then_drops_the_source(): void
    {
        $q = $this->asked();
        $this->post('/admin/bank/archive', ['ids' => [Question::where('theme_id', $q->theme_id)->where('id', '!=', $q->id)->value('id')]]);
        $src = Theme::find($q->theme_id);
        $dst = Theme::where('id', '!=', $src->id)->first();
        $count = Question::where('theme_id', $src->id)->count();
        $dstBefore = Question::where('theme_id', $dst->id)->count();

        $this->post('/admin/bank/preview', ['action' => 'merge_theme', 'theme_id' => $src->id, 'target_id' => $dst->id])->assertOk()->assertSee($dst->name);
        $this->post('/admin/bank/apply', ['action' => 'merge_theme', 'theme_id' => $src->id, 'target_id' => $dst->id])->assertRedirect();

        $this->assertNull(Theme::find($src->id));
        $this->assertSame($dstBefore + $count, Question::where('theme_id', $dst->id)->count());
        $this->assertSame($dst->id, $q->fresh()->theme_id);
        $this->assertSame(1, \DB::table('attempt_questions')->where('question_id', $q->id)->count());
    }

    public function test_merging_a_theme_into_itself_is_refused(): void
    {
        $t = Theme::first();
        $this->post('/admin/bank/apply', ['action' => 'merge_theme', 'theme_id' => $t->id, 'target_id' => $t->id])->assertStatus(422);
        $this->assertNotNull(Theme::find($t->id));
    }

    // ------------------------------------------------------------ déplacer, copier, nouvelle version

    public function test_move_changes_the_theme(): void
    {
        $q = $this->neverAsked();
        $dst = Theme::where('id', '!=', $q->theme_id)->first();
        $this->post('/admin/bank/move', ['ids' => [$q->id], 'target_id' => $dst->id])->assertRedirect();
        $this->assertSame($dst->id, $q->fresh()->theme_id);
    }

    public function test_duplicate_creates_a_deactivated_copy_with_a_new_code(): void
    {
        $q = $this->neverAsked();
        $this->post("/admin/bank/{$q->id}/duplicate")->assertRedirect();

        $copy = Question::where('id', '!=', $q->id)->orderByDesc('id')->first();
        $this->assertNotSame($q->code, $copy->code);
        $this->assertFalse($copy->is_active);
        $this->assertSame($q->text, $copy->text);
        $this->assertSame($q->options()->count(), $copy->options()->count());
    }

    public function test_a_new_version_replaces_an_asked_question_and_archives_the_old_one(): void
    {
        $q = $this->asked();
        $payload = ['theme' => $q->theme->name, 'type' => 'u', 'text' => 'Texte entièrement revu ?', 'explanation' => 'E', 'source' => 'S',
            'options' => ['Un', 'Deux'], 'correct' => [1], 'is_active' => '1'];   // type et nombre d'options changés : impossible en simple modification

        $this->put("/admin/bank/{$q->id}", $payload)->assertStatus(422);
        $this->put("/admin/bank/{$q->id}/replace", $payload)->assertRedirect();

        $this->assertTrue($q->fresh()->isArchived());
        $this->assertSame(1, \DB::table('attempt_questions')->where('question_id', $q->id)->count(), 'l\'ancien résultat garde l\'ancienne version');
        $new = Question::where('text', 'Texte entièrement revu ?')->firstOrFail();
        $this->assertNotSame($q->code, $new->code);
        $this->assertFalse($new->isArchived());
    }

    // ------------------------------------------------------------ volet de modification rapide

    public function test_panel_returns_a_fragment_without_the_page_layout(): void
    {
        $q = $this->neverAsked();
        $this->get("/admin/bank/{$q->id}/panel")->assertOk()->assertSee($q->text)->assertDontSee('<html', false);
    }

    public function test_quick_save_answers_json_and_invalid_input_returns_the_form_with_problems(): void
    {
        $q = $this->neverAsked();
        $ok = ['theme' => $q->theme->name, 'type' => $q->type, 'text' => 'Modifiée vite ?', 'explanation' => 'E', 'source' => 'S',
            'options' => ['A', 'B', 'C', 'D'], 'correct' => [0, 1], 'is_active' => '1'];
        if ($q->type === 'u') { $ok['correct'] = [0]; }

        $this->putJson("/admin/bank/{$q->id}", $ok, ['X-Quick-Edit' => '1'])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame('Modifiée vite ?', $q->fresh()->text);

        $this->putJson("/admin/bank/{$q->id}", ['text' => ''] + $ok, ['X-Quick-Edit' => '1'])->assertStatus(422)->assertJson(['ok' => false])->assertJsonStructure(['html']);
        $this->assertSame('Modifiée vite ?', $q->fresh()->text);
    }

    // ------------------------------------------------------------ accès

    public function test_the_new_routes_are_closed_to_guests(): void
    {
        auth()->logout();
        $q = Question::first();
        foreach ([['post', '/admin/bank/preview'], ['post', '/admin/bank/apply'], ['post', '/admin/bank/archive'], ['post', '/admin/bank/move'],
            ['post', "/admin/bank/{$q->id}/duplicate"], ['get', "/admin/bank/{$q->id}/panel"], ['put', '/admin/bank/themes/1']] as [$m, $url]) {
            $this->{$m}($url)->assertRedirect();
        }
        $this->assertSame(32, Question::count());
    }
}
