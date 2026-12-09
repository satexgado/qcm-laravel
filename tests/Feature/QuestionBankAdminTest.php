<?php

namespace Tests\Feature;

use App\Exports\QuestionBankExport;
use App\Models\Attempt;
use App\Models\Question;
use App\Models\Theme;
use App\Models\User;
use App\Services\AttemptService;
use App\Services\BackupService;
use App\Services\QuestionBank;
use App\Services\QuestionBankImport;
use App\Services\QuestionImportStore;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Édition des questions, export et import Excel (aperçu modifiable, puis confirmation). */
class QuestionBankAdminTest extends QcmTestCase
{
    private array $tmpFiles = [];
    private object $backupSpy;

    protected function setUp(): void
    {
        parent::setUp();
        // La sauvegarde réelle (VACUUM INTO) exige une base fichier : on la remplace par un espion.
        $this->backupSpy = new class extends BackupService {
            public array $reasons = [];

            public function create(string $reason = 'manuelle'): ?array
            {
                $this->reasons[] = $reason;

                return [];
            }
        };
        $this->app->instance(BackupService::class, $this->backupSpy);
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpFiles as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    // ------------------------------------------------------------ outils

    /** @param array<int, array<int, mixed>> $rows */
    private function xlsx(array $rows, string $sheet = 'Questions'): string
    {
        // L'export installe un « binder » texte global (propre au processus de test) : on repart du comportement par défaut d'Excel.
        \PhpOffice\PhpSpreadsheet\Cell\Cell::setValueBinder(new \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder());
        $ss = new Spreadsheet();
        $ss->getActiveSheet()->setTitle($sheet);
        $ss->getActiveSheet()->fromArray($rows, null, 'A1', true);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'qcmbank-'.bin2hex(random_bytes(4)).'.xlsx';
        (new Xlsx($ss))->save($path);
        $this->tmpFiles[] = $path;

        return $path;
    }

    /** Ligne au format du fichier d'export. */
    private function line(?string $code, string $theme, string $type, string $text, array $options, mixed $answer, string $expl = 'Explication', string $source = 'Test', string $active = 'Oui'): array
    {
        $opts = array_pad($options, QuestionBankExport::OPTION_COLUMNS, '');

        return array_merge([$code ?? '', $theme, $type, $text], $opts, [$answer, $expl, $source, $active]);
    }

    private function upload(string $path, string $name = 'banque.xlsx')
    {
        return $this->post('/admin/bank/import', ['file' => new UploadedFile($path, $name, null, null, true)]);
    }

    private function tokenFrom($response): string
    {
        $response->assertRedirect();

        return basename(parse_url($response->headers->get('Location'), PHP_URL_PATH));
    }

    private function exportedRows(): array
    {
        return array_merge([QuestionBankExport::headers()], Question::with(['theme', 'options'])->orderBy('code')->get()->map(fn ($q) => QuestionBankExport::row($q))->all());
    }

    private function formPayload(array $over = []): array
    {
        return array_merge([
            'theme' => 'Thème 0', 'type' => 'u', 'text' => 'Quelle est la capitale du Sénégal ?', 'explanation' => 'Dakar.', 'source' => 'Test',
            'options' => ['Dakar', 'Thiès', 'Saint-Louis', 'Kaolack'], 'correct' => [0], 'is_active' => '1',
        ], $over);
    }

    /** Une question (jamais « Vrai / Faux ») déjà posée ; la tentative reste EN COURS. */
    private function asked(): Question
    {
        $this->startAttempt();

        return Attempt::firstOrFail()->items()->with('question.options')->orderBy('position')->get()->map->question->first(fn ($q) => $q->type !== 'v');
    }

    // ------------------------------------------------------------ règles communes

    public function test_validator_enforces_every_rule(): void
    {
        $bank = new QuestionBank();
        $ok = QuestionBank::normalize($this->formPayloadToData());
        $this->assertSame([], $bank->validate($ok));

        $cases = [
            'type' => ['type' => 'x'],
            'énoncé vide' => ['text' => ' '],
            'thème vide' => ['theme' => ''],
            'une seule proposition' => ['options' => [['label' => 'A', 'correct' => true]]],
            '9 propositions' => ['options' => array_map(fn ($i) => ['label' => "P$i", 'correct' => $i === 0], range(0, 8))],
            'libellés identiques' => ['options' => [['label' => 'Dakar', 'correct' => true], ['label' => ' dakar ', 'correct' => false]]],
            'proposition vide' => ['options' => [['label' => 'Dakar', 'correct' => true], ['label' => '', 'correct' => false]]],
            'unique sans bonne réponse' => ['options' => [['label' => 'A', 'correct' => false], ['label' => 'B', 'correct' => false]]],
            'unique avec 2 bonnes' => ['options' => [['label' => 'A', 'correct' => true], ['label' => 'B', 'correct' => true], ['label' => 'C', 'correct' => false]]],
            'multiple avec 1 bonne' => ['type' => 'm', 'options' => [['label' => 'A', 'correct' => true], ['label' => 'B', 'correct' => false], ['label' => 'C', 'correct' => false]]],
            'multiple toutes bonnes' => ['type' => 'm', 'options' => [['label' => 'A', 'correct' => true], ['label' => 'B', 'correct' => true]]],
            'vrai/faux sans réponse' => ['type' => 'v', 'options' => [['label' => 'Vrai', 'correct' => false], ['label' => 'Faux', 'correct' => false]]],
            'code invalide' => ['code' => 'ABC DEF'],
            'code déjà pris' => ['code' => 'Q001'],
        ];
        foreach ($cases as $name => $over) {
            $this->assertNotSame([], $bank->validate(QuestionBank::normalize($over + $this->formPayloadToData())), "doit être refusé : $name");
        }

        $this->assertSame([], $bank->validate(QuestionBank::normalize(['type' => 'm', 'options' => [['label' => 'A', 'correct' => true], ['label' => 'B', 'correct' => true], ['label' => 'C', 'correct' => false]]] + $this->formPayloadToData())));
        $this->assertSame([], $bank->validate(QuestionBank::normalize(['type' => 'v', 'options' => [['label' => 'x', 'correct' => false], ['label' => 'y', 'correct' => true]]] + $this->formPayloadToData())), 'vrai/faux : libellés imposés');
        $this->assertNotSame([], $bank->validate(QuestionBank::normalize(['theme' => 'Inconnu'] + $this->formPayloadToData()), null, false), 'thème inconnu refusé sans autorisation');
    }

    private function formPayloadToData(): array
    {
        return ['code' => null, 'theme' => 'Thème 0', 'type' => 'u', 'text' => 'Question ?', 'explanation' => 'E', 'source' => 'S', 'active' => true,
            'options' => [['label' => 'A', 'correct' => true], ['label' => 'B', 'correct' => false], ['label' => 'C', 'correct' => false], ['label' => 'D', 'correct' => false]]];
    }

    // ------------------------------------------------------------ formulaire

    public function test_create_a_question_with_the_next_code(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/bank/create')->assertOk()->assertSee('Nouvelle question');

        $this->post('/admin/bank', $this->formPayload())->assertRedirect();
        $q = Question::where('text', 'Quelle est la capitale du Sénégal ?')->firstOrFail();

        $this->assertSame('Q033', $q->code);   // 32 questions de test : Q001 → Q032
        $this->assertSame('u', $q->type);
        $this->assertSame(['Dakar', 'Thiès', 'Saint-Louis', 'Kaolack'], $q->options->pluck('label')->all());
        $this->assertSame([true, false, false, false], $q->options->pluck('is_correct')->all());
        $this->assertTrue($q->is_active);
    }

    public function test_create_with_a_new_theme_and_a_true_false_question(): void
    {
        $this->actingAs($this->admin());
        $this->post('/admin/bank', $this->formPayload(['type' => 'v', 'options' => ['Vrai', 'Faux'], 'correct' => [1], 'new_theme' => 'Nouveau thème', 'text' => 'Dakar est au Mali ?']))->assertRedirect();

        $q = Question::where('text', 'Dakar est au Mali ?')->firstOrFail();
        $this->assertSame('Nouveau thème', $q->theme->name);
        $this->assertSame(['Vrai', 'Faux'], $q->options->pluck('label')->all());
        $this->assertSame([false, true], $q->options->pluck('is_correct')->all());
    }

    public function test_invalid_form_shows_the_problems_and_writes_nothing(): void
    {
        $this->actingAs($this->admin());
        $before = Question::count();
        $this->post('/admin/bank', $this->formPayload(['correct' => [0, 1]]))->assertStatus(422)->assertSee('pas été enregistrée')->assertSee('exactement 1 bonne réponse');
        $this->assertSame($before, Question::count());
    }

    public function test_update_keeps_option_ids_and_applies_changes(): void
    {
        $this->actingAs($this->admin());
        $q = Question::where('type', 'u')->with('options')->first();
        $ids = $q->options->pluck('id')->all();

        $this->get("/admin/bank/{$q->id}/edit")->assertOk()->assertSee($q->code);
        $this->put("/admin/bank/{$q->id}", $this->formPayload(['text' => 'Texte corrigé ?', 'options' => ['Alpha', 'Bravo', 'Charlie', 'Delta'], 'correct' => [2]]))->assertRedirect();

        $q->refresh()->load('options');
        $this->assertSame('Texte corrigé ?', $q->text);
        $this->assertSame($ids, $q->options->pluck('id')->all(), 'les identifiants de propositions sont conservés');
        $this->assertSame(['Alpha', 'Bravo', 'Charlie', 'Delta'], $q->options->pluck('label')->all());
        $this->assertSame([false, false, true, false], $q->options->pluck('is_correct')->all());
    }

    public function test_delete_only_when_never_asked(): void
    {
        $this->actingAs($this->admin());
        $asked = $this->asked();
        $never = Question::whereNotIn('id', \Illuminate\Support\Facades\DB::table('attempt_questions')->pluck('question_id'))->firstOrFail();

        $this->delete("/admin/bank/{$asked->id}")->assertRedirect();
        $this->assertNotNull(Question::find($asked->id), 'une question déjà posée ne se supprime pas');

        $this->delete("/admin/bank/{$never->id}")->assertRedirect(route('admin.bank'));
        $this->assertNull(Question::find($never->id));
    }

    // ------------------------------------------------------------ questions déjà posées / tests en cours

    public function test_an_asked_question_can_be_corrected_extended_but_not_shrunk_or_retyped(): void
    {
        $this->actingAs($this->admin());
        $q = $this->asked();
        app(AttemptService::class)->submit(Attempt::firstOrFail(), 'manuel');   // posée, mais plus en cours
        $bank = new QuestionBank();
        $d = $bank->toData($q);

        $fix = $d;
        $fix['options'][1]['label'] = 'Libellé corrigé';
        $this->assertSame([], $bank->validate($fix, $q), 'corriger un texte est permis ('.$q->type.')');

        $add = $d;
        $add['options'][] = ['label' => 'Une proposition de plus', 'correct' => false];
        $this->assertSame([], $bank->validate($add, $q), 'ajouter une proposition est permis ('.$q->type.')');

        $shrink = $d;
        array_pop($shrink['options']);
        $this->assertStringContainsString('supprimer de proposition', implode(' ', $bank->validate($shrink, $q)));

        // Changement de type valide « sur le papier » (la structure respecte la règle du nouveau type) : refusé car déjà posée.
        $retype = $d;
        if ($q->type === 'u') {
            $retype['type'] = 'm';
            $retype['options'][1]['correct'] = true;
        } else {
            $retype['type'] = 'u';
            $retype['options'][1]['correct'] = false;
        }
        $this->assertStringContainsString('changer son type', implode(' ', $bank->validate($retype, $q)));
    }

    public function test_correct_answers_are_locked_while_a_test_is_open_then_free(): void
    {
        $q = $this->asked();                      // la tentative reste EN COURS
        $bank = new QuestionBank();
        $d = $bank->toData($q);
        $flip = $d;
        if ($q->type === 'u') {                       // la bonne réponse passe de la proposition A à la B
            $flip['options'][0]['correct'] = false;
            $flip['options'][1]['correct'] = true;
        } else {                                      // choix multiples : une 3e bonne réponse
            $flip['options'][2]['correct'] = true;
        }
        $this->assertStringContainsString('test(s) en cours', implode(' ', $bank->validate($flip, $q)));

        app(AttemptService::class)->submit(Attempt::firstOrFail(), 'manuel');   // le test se termine
        $this->assertStringNotContainsString('test(s) en cours', implode(' ', $bank->validate($flip, $q)));
    }

    // ------------------------------------------------------------ export

    public function test_export_has_headers_letters_and_true_false(): void
    {
        $sheets = (new QuestionBankExport())->sheets();
        $rows = $sheets[0]->array();

        $this->assertSame(['Code', 'Thème', 'Type', 'Question'], array_slice($rows[0], 0, 4));
        $this->assertSame('Option H', $rows[0][11]);
        $this->assertSame(['Bonne(s) réponse(s)', 'Explication', 'Source', 'Active'], array_slice($rows[0], 12));
        $this->assertCount(33, $rows);   // titres + 32 questions

        $by = collect(array_slice($rows, 1))->keyBy(0);
        $m = Question::where('type', 'm')->orderBy('code')->first();
        $this->assertSame('A,B', $by[$m->code][12]);
        $this->assertSame('Choix multiples', $by[$m->code][2]);
        $v = Question::where('type', 'v')->orderBy('code')->first();
        $this->assertSame('Vrai', $by[$v->code][12]);
        $this->assertSame('Vrai / Faux', $by[$v->code][2]);
        $this->assertSame('Oui', $by[$m->code][15]);
        $this->assertSame("Mode d'emploi", $sheets[1]->title());
    }

    public function test_export_route_downloads_an_xlsx_and_respects_the_filter(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/bank/export.xlsx')->assertOk()->assertDownload();

        $ids = app(\App\Http\Controllers\Admin\BankController::class)->filteredIds(['type' => 'm']);
        $rows = (new QuestionBankExport($ids))->sheets()[0]->array();
        $this->assertCount(1 + Question::where('type', 'm')->count(), $rows);
    }

    public function test_cells_are_text_so_formulas_and_numbers_survive(): void
    {
        $q = Question::orderBy('code')->first();            // première ligne de données du fichier (ligne 2)
        $q->options()->where('position', 0)->update(['label' => '1944']);
        $q->update(['text' => '=1+1']);

        $raw = Excel::raw(new QuestionBankExport(), \Maatwebsite\Excel\Excel::XLSX);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'raw-'.bin2hex(random_bytes(3)).'.xlsx';
        file_put_contents($path, $raw);
        $this->tmpFiles[] = $path;

        $sheet = IOFactory::load($path)->getSheetByName('Questions');
        $this->assertSame('=1+1', $sheet->getCell('D2')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('D2')->getDataType(), 'texte, jamais une formule');
        $this->assertSame('1944', (string) $sheet->getCell('E2')->getValue());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());
    }

    public function test_export_then_import_is_lossless(): void
    {
        $raw = Excel::raw(new QuestionBankExport(), \Maatwebsite\Excel\Excel::XLSX);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'rt-'.bin2hex(random_bytes(3)).'.xlsx';
        file_put_contents($path, $raw);
        $this->tmpFiles[] = $path;

        $parsed = (new QuestionBankImport())->parse($path);
        $this->assertNull($parsed['error']);
        $this->assertCount(32, $parsed['rows']);
        foreach ($parsed['rows'] as $r) {
            $ev = (new QuestionBankImport())->evaluate($r, false);
            $this->assertSame('unchanged', $ev['status'], "ligne {$r['n']} ({$r['data']['code']}) : ".implode(' | ', $ev['messages']).implode(',', $ev['changes']));
        }
    }

    // ------------------------------------------------------------ import : fichier

    public function test_import_rejects_bad_files(): void
    {
        $this->actingAs($this->admin());

        $csv = sys_get_temp_dir().DIRECTORY_SEPARATOR.'x-'.bin2hex(random_bytes(3)).'.csv';
        file_put_contents($csv, "a;b\n1;2\n");
        $this->tmpFiles[] = $csv;
        $this->upload($csv, 'banque.csv')->assertSessionHasErrors('file');

        $fake = sys_get_temp_dir().DIRECTORY_SEPARATOR.'y-'.bin2hex(random_bytes(3)).'.xlsx';
        file_put_contents($fake, 'ceci n’est pas un classeur');
        $this->tmpFiles[] = $fake;
        $this->upload($fake)->assertSessionHasErrors('file');

        $noCol = $this->xlsx([['Code', 'Thème', 'Type'], ['Q001', 'T', 'Choix unique']]);
        $this->upload($noCol)->assertSessionHasErrors('file');
        $this->assertStringContainsString('Colonne(s) manquante(s)', session('errors')->first('file'));
    }

    public function test_import_requires_the_admin_and_the_server_pc(): void
    {
        $path = $this->xlsx($this->exportedRows());
        $this->post('/admin/bank/import', ['file' => new UploadedFile($path, 'b.xlsx', null, null, true)])->assertRedirect(route('admin.login'));
        $this->get('/admin/bank/import')->assertRedirect(route('admin.login'));
        $this->get('/admin/bank/export.xlsx')->assertRedirect(route('admin.login'));

        $this->actingAs($this->admin());
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->get('/admin/bank/import')->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.50'])->get('/admin/bank/export.xlsx')->assertForbidden();
    }

    // ------------------------------------------------------------ import : aperçu, correction, application

    private function sampleFile(): string
    {
        $rows = $this->exportedRows();
        $rows[1][4] = 'Libellé modifié';     // Q001 : option A modifiée
        $rows[] = $this->line(null, 'Thème 1', 'Choix unique', 'Nouvelle question ?', ['Oui', 'Non', 'Peut-être'], 'A');
        $rows[] = $this->line(null, 'Thème 1', 'Choix unique', 'Question cassée ?', ['X', 'Y'], 'C');   // lettre inexistante
        $rows[] = $this->line('Q900', 'Thème 9 inconnu', 'Vrai / Faux', 'Vrai ou faux ?', [], 'Faux');

        return $this->xlsx($rows);
    }

    public function test_preview_classifies_rows_and_writes_nothing(): void
    {
        $this->actingAs($this->admin());
        $before = Question::count();
        $label = Question::where('code', 'Q001')->first()->options()->where('position', 0)->value('label');

        $token = $this->tokenFrom($this->upload($this->sampleFile()));
        $res = $this->get("/admin/bank/import/$token")->assertOk();
        $res->assertSee('rien n\'est encore enregistré', false)->assertSee('Libellé modifié')->assertSee('Nouvelle question ?')->assertSee('Question cassée ?');
        $res->assertSee('ne correspond à aucune proposition')->assertSee('Thème inconnu')->assertSee('Créer les nouveaux thèmes');

        $this->assertSame($before, Question::count());
        $this->assertSame($label, Question::where('code', 'Q001')->first()->options()->where('position', 0)->value('label'));
        $this->assertSame([], $this->backupSpy->reasons, 'aucune sauvegarde tant que rien n\'est appliqué');
    }

    public function test_a_broken_row_can_be_fixed_in_the_preview_then_applied(): void
    {
        $this->actingAs($this->admin());
        $token = $this->tokenFrom($this->upload($this->sampleFile()));
        $staged = QuestionImportStore::load($token, auth()->id());
        $broken = collect($staged['rows'])->first(fn ($r) => $r['data']['text'] === 'Question cassée ?');

        // Correction directe dans l'aperçu : bonne réponse B au lieu de « C » (qui n'existe pas).
        $this->post("/admin/bank/import/$token/rows/{$broken['n']}", $this->formPayload([
            'text' => 'Question corrigée ?', 'theme' => 'Thème 1', 'options' => ['X', 'Y'], 'correct' => [1], 'code' => '',
        ]))->assertRedirect();
        $this->get("/admin/bank/import/$token?show=all")->assertSee('Question corrigée ?')->assertDontSee('Question cassée ?');

        // « Q900 » : thème inconnu → refusé tant que la case n'est pas cochée
        $this->post("/admin/bank/import/$token/settings", ['allow_new_themes' => '1'])->assertRedirect();

        $this->post("/admin/bank/import/$token/apply")->assertRedirect(route('admin.bank'));

        $this->assertSame(['avant-import-banque'], $this->backupSpy->reasons);
        $this->assertSame('Libellé modifié', Question::where('code', 'Q001')->first()->options()->where('position', 0)->value('label'));
        $this->assertNotNull(Question::where('text', 'Nouvelle question ?')->first());
        $fixed = Question::where('text', 'Question corrigée ?')->firstOrFail();
        $this->assertSame([false, true], $fixed->options->pluck('is_correct')->all());
        $q900 = Question::where('code', 'Q900')->firstOrFail();
        $this->assertSame('Thème 9 inconnu', $q900->theme->name);
        $this->assertSame([false, true], $q900->options->pluck('is_correct')->all());   // « Faux »
        $this->assertSame(32 + 3, Question::count(), 'aucune question existante supprimée ; 3 créées');
        $this->assertNull(QuestionImportStore::load($token, auth()->id()), 'la copie de travail est supprimée après application');
    }

    public function test_broken_rows_are_skipped_and_excluded_rows_are_not_applied(): void
    {
        $this->actingAs($this->admin());
        $token = $this->tokenFrom($this->upload($this->sampleFile()));
        $staged = QuestionImportStore::load($token, auth()->id());
        $new = collect($staged['rows'])->first(fn ($r) => $r['data']['text'] === 'Nouvelle question ?');

        $this->post("/admin/bank/import/$token/rows/{$new['n']}", ['action' => 'toggle'])->assertRedirect();   // exclue
        $this->post("/admin/bank/import/$token/apply")->assertRedirect(route('admin.bank'));

        $this->assertNull(Question::where('text', 'Nouvelle question ?')->first(), 'ligne exclue : non importée');
        $this->assertNull(Question::where('text', 'Question cassée ?')->first(), 'ligne en erreur : non importée');
        $this->assertNull(Question::where('code', 'Q900')->first(), 'thème inconnu non autorisé : non importée');
        $this->assertSame('Libellé modifié', Question::where('code', 'Q001')->first()->options()->where('position', 0)->value('label'), 'la ligne valide est appliquée');
    }

    public function test_reset_restores_the_content_of_the_file(): void
    {
        $this->actingAs($this->admin());
        $token = $this->tokenFrom($this->upload($this->sampleFile()));
        $row = collect(QuestionImportStore::load($token, auth()->id())['rows'])->first(fn ($r) => $r['data']['text'] === 'Nouvelle question ?');

        $this->post("/admin/bank/import/$token/rows/{$row['n']}", $this->formPayload(['text' => 'Changé à la main ?', 'code' => '']))->assertRedirect();
        $this->assertSame('Changé à la main ?', collect(QuestionImportStore::load($token, auth()->id())['rows'])->firstWhere('n', $row['n'])['data']['text']);

        $this->post("/admin/bank/import/$token/rows/{$row['n']}", ['action' => 'reset'])->assertRedirect();
        $this->assertSame('Nouvelle question ?', collect(QuestionImportStore::load($token, auth()->id())['rows'])->firstWhere('n', $row['n'])['data']['text']);
    }

    public function test_the_edited_preview_is_revalidated_on_the_server(): void
    {
        $this->actingAs($this->admin());
        $token = $this->tokenFrom($this->upload($this->sampleFile()));
        $row = collect(QuestionImportStore::load($token, auth()->id())['rows'])->first(fn ($r) => $r['data']['text'] === 'Nouvelle question ?');

        // Charge forgée : choix multiples avec une seule bonne réponse → l'aperçu le marque en erreur, l'import l'ignore.
        $this->post("/admin/bank/import/$token/rows/{$row['n']}", $this->formPayload(['type' => 'm', 'text' => 'Forgée ?', 'options' => ['A', 'B', 'C'], 'correct' => [0], 'code' => '']))->assertRedirect();
        $this->get("/admin/bank/import/$token")->assertSee('Choix multiples : au moins 2 bonnes réponses');
        $this->post("/admin/bank/import/$token/apply")->assertRedirect();
        $this->assertNull(Question::where('text', 'Forgée ?')->first());
    }

    public function test_preview_token_is_private_and_expires(): void
    {
        $owner = $this->admin();
        $this->actingAs($owner);
        $token = $this->tokenFrom($this->upload($this->sampleFile()));

        $this->actingAs(User::factory()->create());   // un autre formateur
        $this->get("/admin/bank/import/$token")->assertNotFound();
        $this->post("/admin/bank/import/$token/apply")->assertNotFound();

        $this->actingAs($owner);
        $this->get("/admin/bank/import/$token")->assertOk();
        $data = json_decode(file_get_contents(QuestionImportStore::path($token)), true);
        $data['created'] = time() - QuestionImportStore::TTL - 5;
        file_put_contents(QuestionImportStore::path($token), json_encode($data));
        $this->get("/admin/bank/import/$token")->assertNotFound();
        $this->get('/admin/bank/import/not-a-token')->assertNotFound();
    }

    public function test_import_updates_by_code_and_formula_cells_are_not_evaluated(): void
    {
        $this->actingAs($this->admin());
        $rows = $this->exportedRows();
        $rows[2][3] = '=1+1';   // énoncé de Q002 : une vraie formule dans le fichier
        $token = $this->tokenFrom($this->upload($this->xlsx($rows)));
        $this->post("/admin/bank/import/$token/apply")->assertRedirect();

        $this->assertSame('=1+1', Question::where('code', 'Q002')->value('text'), 'la formule est conservée comme texte, jamais calculée');
    }

    public function test_true_false_rows_accept_excel_booleans_and_letters(): void
    {
        $path = $this->xlsx([
            QuestionBankExport::headers(),
            $this->line(null, 'Thème 0', 'Vrai / Faux', 'Premier ?', [], true),     // booléen Excel VRAI
            $this->line(null, 'Thème 0', 'vf', 'Second ?', [], 'b'),                // lettre B = Faux
            $this->line(null, 'Thème 0', 'multiple', 'Troisième ?', ['A', 'B', 'C', 'D'], 'a ; c'),
        ]);
        $parsed = (new QuestionBankImport())->parse($path);
        $this->assertNull($parsed['error']);
        $this->assertSame([true, false], array_column($parsed['rows'][0]['data']['options'], 'correct'));
        $this->assertSame([false, true], array_column($parsed['rows'][1]['data']['options'], 'correct'));
        $this->assertSame([true, false, true, false], array_column($parsed['rows'][2]['data']['options'], 'correct'));
        $this->assertSame('m', $parsed['rows'][2]['data']['type']);
    }

    public function test_bank_page_links_to_the_new_screens(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/bank')->assertOk()->assertSee('Nouvelle question')->assertSee('Importer (Excel)')->assertSee('Exporter la banque (Excel)')->assertSee('openQuick', false);
    }
}
