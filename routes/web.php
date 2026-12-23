<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AttemptController;
use App\Http\Controllers\ParticipantController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\SurveyPublicController;
use App\Http\Middleware\AdminIdleTimeout;
use App\Http\Middleware\AdminLocalOnly;
use Illuminate\Support\Facades\Route;

// ---- Candidat ----
Route::get('/', [ParticipantController::class, 'home'])->name('home');
Route::get('/e/{code}', [ParticipantController::class, 'link'])->name('evaluation.link');
Route::post('/evaluation', [ParticipantController::class, 'evaluation'])->name('evaluation.start');
Route::post('/entrainement', [ParticipantController::class, 'training'])->name('training.start');

// ---- Sondages (côté participant) : saisie du code, page, puis API JSON sans session ni cookie (jeton d'appareil dans l'en-tête X-Device) ----
Route::get('/s', [SurveyPublicController::class, 'enter'])->name('survey.enter');
Route::post('/s', [SurveyPublicController::class, 'lookup'])->name('survey.lookup');
Route::get('/s/{code}', [SurveyPublicController::class, 'show'])->name('survey.show')->where('code', '[A-Za-z0-9\-]{6,12}');

// Test de joignabilité depuis un téléphone : si « QCM OK » s'affiche, le réseau, le pare-feu et l'adresse sont bons.
Route::get('/ping', fn () => response('QCM OK', 200)->header('Content-Type', 'text/plain; charset=utf-8')->header('Cache-Control', 'no-store'))->name('ping');

// Page « Salle » (publique, lecture seule) : adresse, QR code, Wi-Fi, fiche A4
Route::get('/salle', [RoomController::class, 'show'])->name('room');
Route::get('/salle/state', [RoomController::class, 'state'])->name('room.state');

$stateless = [
    \Illuminate\Cookie\Middleware\EncryptCookies::class,
    \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
    \Illuminate\Session\Middleware\StartSession::class,
    \Illuminate\View\Middleware\ShareErrorsFromSession::class,
    \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
];
Route::prefix('attempt/{token}')->name('attempt.')->group(function () use ($stateless) {
    Route::get('/', [AttemptController::class, 'show'])->name('show');
    // API JSON du quiz : le jeton de tentative suffit. Sans session ni cookies (aucun fichier de session lu/écrit par requête).
    Route::put('sync', [AttemptController::class, 'sync'])->name('sync')->withoutMiddleware($stateless);
    Route::post('submit', [AttemptController::class, 'submit'])->name('submit')->withoutMiddleware($stateless);
    // Statut seul (la page de résultat revient au quiz si le formateur rouvre le test)
    Route::get('status', [AttemptController::class, 'status'])->name('status')->withoutMiddleware($stateless);
    Route::get('result', [AttemptController::class, 'result'])->name('result');
    Route::get('pdf', [AttemptController::class, 'pdf'])->name('pdf');
});

Route::prefix('s/{code}')->where(['code' => '[A-Za-z0-9\-]{6,12}'])->name('survey.')->withoutMiddleware($stateless)->group(function () {
    Route::get('etat', [SurveyPublicController::class, 'stateJson'])->name('state');
    Route::post('join', [SurveyPublicController::class, 'join'])->name('join');
    Route::put('reponse', [SurveyPublicController::class, 'answer'])->name('answer');
    Route::post('terminer', [SurveyPublicController::class, 'complete'])->name('complete');
    Route::post('question', [SurveyPublicController::class, 'ask'])->name('ask');
    Route::put('question/{qa}/vote', [SurveyPublicController::class, 'vote'])->name('vote')->whereNumber('qa');
});

// ---- Espace formateur ----
Route::prefix('admin')->name('admin.')->middleware(AdminLocalOnly::class)->group(function () {
    Route::get('login', [Admin\AuthController::class, 'show'])->name('login');
    Route::post('login', [Admin\AuthController::class, 'login'])->name('login.submit');

    Route::middleware(['auth', AdminIdleTimeout::class])->group(function () {
        Route::post('logout', [Admin\AuthController::class, 'logout'])->name('logout');
        Route::redirect('/', '/admin/results');

        Route::get('results', [Admin\ResultsController::class, 'index'])->name('results');
        Route::get('results/{attempt}', [Admin\ResultsController::class, 'show'])->name('results.show');
        Route::get('results/{attempt}/pdf', [Admin\ResultsController::class, 'pdf'])->name('results.pdf');
        Route::get('results/{attempt}/attestation', [Admin\ResultsController::class, 'certificate'])->name('results.certificate');
        Route::post('results/{attempt}/reinvite', [Admin\ResultsController::class, 'reinvite'])->name('results.reinvite');

        Route::get('invitations', [Admin\InvitationController::class, 'index'])->name('invitations');
        Route::post('invitations', [Admin\InvitationController::class, 'store'])->name('invitations.store');
        Route::get('invitations/cartes', [Admin\InvitationController::class, 'cards'])->name('invitations.cards');
        Route::get('invitations/{invitation}/qr', [Admin\InvitationController::class, 'qr'])->name('invitations.qr');
        Route::post('invitations/batch', [Admin\InvitationController::class, 'batch'])->name('invitations.batch');
        Route::post('invitations/{invitation}/revoke', [Admin\InvitationController::class, 'revoke'])->name('invitations.revoke');
        Route::delete('invitations/{invitation}', [Admin\InvitationController::class, 'destroy'])->name('invitations.destroy');

        Route::put('participants/{participant}', [Admin\ParticipantController::class, 'update'])->name('participants.update');

        Route::post('room/ack', [RoomController::class, 'acknowledge'])->name('room.ack');

        Route::get('stats', [Admin\StatsController::class, 'index'])->name('stats');

        Route::get('bank', [Admin\BankController::class, 'index'])->name('bank');
        // Édition, export et import Excel de la banque (les routes fixes AVANT « bank/{question} »)
        Route::get('bank/create', [Admin\QuestionController::class, 'create'])->name('bank.create');
        Route::post('bank', [Admin\QuestionController::class, 'store'])->name('bank.store');
        Route::get('bank/export.xlsx', [Admin\QuestionController::class, 'export'])->name('bank.export');
        Route::get('bank/import', [Admin\QuestionController::class, 'importForm'])->name('bank.import');
        Route::post('bank/import', [Admin\QuestionController::class, 'importUpload'])->name('bank.import.upload');
        Route::get('bank/import/{token}', [Admin\QuestionController::class, 'importPreview'])->name('bank.import.preview')->where('token', '[a-f0-9]{40}');
        Route::post('bank/import/{token}/settings', [Admin\QuestionController::class, 'importSettings'])->name('bank.import.settings')->where('token', '[a-f0-9]{40}');
        Route::post('bank/import/{token}/rows/{n}', [Admin\QuestionController::class, 'importRow'])->name('bank.import.row')->where('token', '[a-f0-9]{40}')->whereNumber('n');
        Route::post('bank/import/{token}/apply', [Admin\QuestionController::class, 'importApply'])->name('bank.import.apply')->where('token', '[a-f0-9]{40}');
        Route::get('bank/{question}/edit', [Admin\QuestionController::class, 'edit'])->name('bank.edit');
        Route::put('bank/{question}', [Admin\QuestionController::class, 'update'])->name('bank.update');
        Route::delete('bank/{question}', [Admin\QuestionController::class, 'destroy'])->name('bank.destroy');
        Route::post('bank/bulk', [Admin\BankController::class, 'bulk'])->name('bank.bulk');
        Route::post('bank/{question}/toggle', [Admin\BankController::class, 'toggle'])->name('bank.toggle');
        Route::get('bank/{question}/panel', [Admin\QuestionController::class, 'panel'])->name('bank.panel');
        Route::get('bank/{question}/duplicate', [Admin\QuestionController::class, 'duplicate'])->name('bank.duplicate');
        Route::match(['post', 'put'], 'bank/{question}/replace', [Admin\QuestionController::class, 'replace'])->name('bank.replace');   // PUT : le formulaire de modification porte _method=PUT
        // Gestion de la banque : aperçu d'impact puis exécution des suppressions / fusions, archivage, déplacement, thèmes.
        Route::post('bank/preview', [Admin\BankManageController::class, 'preview'])->name('bank.preview');
        Route::post('bank/apply', [Admin\BankManageController::class, 'apply'])->name('bank.apply');
        Route::post('bank/archive', [Admin\BankManageController::class, 'archive'])->name('bank.archive');
        Route::post('bank/move', [Admin\BankManageController::class, 'move'])->name('bank.move');
        Route::put('bank/themes/{theme}', [Admin\BankManageController::class, 'renameTheme'])->name('bank.themes.rename');

        Route::get('backups', [Admin\BackupController::class, 'index'])->name('backups');
        Route::post('backups', [Admin\BackupController::class, 'create'])->name('backups.create');
        Route::post('backups/upload', [Admin\BackupController::class, 'upload'])->name('backups.upload');
        Route::post('backups/purge', [Admin\BackupController::class, 'purge'])->name('backups.purge');
        Route::post('backups/password', [Admin\BackupController::class, 'password'])->name('backups.password');
        Route::post('backups/settings', [Admin\BackupController::class, 'settings'])->name('backups.settings');
        Route::get('backups/{name}/download', [Admin\BackupController::class, 'download'])->name('backups.download');
        Route::post('backups/{name}/restore', [Admin\BackupController::class, 'restore'])->name('backups.restore');
        Route::delete('backups/{name}', [Admin\BackupController::class, 'destroy'])->name('backups.destroy');

        Route::post('results/{attempt}/time', [Admin\AttemptControlController::class, 'addTime'])->name('attempts.time');
        Route::post('results/{attempt}/reopen', [Admin\AttemptControlController::class, 'reopen'])->name('attempts.reopen');
        Route::post('session/time', [Admin\AttemptControlController::class, 'addTimeAll'])->name('session.time');
        Route::post('session/close-all', [Admin\AttemptControlController::class, 'closeAll'])->name('session.close');
        Route::post('session/lock', [Admin\AttemptControlController::class, 'lock'])->name('session.lock');
        Route::get('journal', [Admin\JournalController::class, 'index'])->name('journal');
        Route::get('live', [Admin\LiveController::class, 'index'])->name('live');
        Route::get('live/data', [Admin\LiveController::class, 'data'])->name('live.data');

        Route::get('accounts', [Admin\AccountController::class, 'index'])->name('accounts');
        Route::post('accounts', [Admin\AccountController::class, 'store'])->name('accounts.store');
        Route::post('accounts/password', [Admin\AccountController::class, 'changePassword'])->name('accounts.password');
        Route::post('accounts/{user}/reset', [Admin\AccountController::class, 'reset'])->name('accounts.reset');
        Route::delete('accounts/{user}', [Admin\AccountController::class, 'destroy'])->name('accounts.destroy');

        Route::get('settings', [Admin\SettingsController::class, 'edit'])->name('settings');
        Route::post('settings', [Admin\SettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/logo', [Admin\SettingsController::class, 'logo'])->name('settings.logo');
        Route::delete('settings/logo', [Admin\SettingsController::class, 'removeLogo'])->name('settings.logo.remove');

        Route::get('export.xlsx', [Admin\ExportController::class, 'xlsx'])->name('export');

        // Sondages : liste, éditeur, ouverture, résultats, exports ; session en direct (pilotage, projection, Q&R).
        Route::get('surveys', [Admin\SurveyController::class, 'index'])->name('surveys');
        Route::get('surveys/create', [Admin\SurveyController::class, 'create'])->name('surveys.create');
        Route::post('surveys', [Admin\SurveyController::class, 'store'])->name('surveys.store');
        Route::post('surveys/words', [Admin\SurveyController::class, 'words'])->name('surveys.words');
        Route::get('surveys/{survey}/edit', [Admin\SurveyController::class, 'edit'])->name('surveys.edit');
        Route::put('surveys/{survey}', [Admin\SurveyController::class, 'update'])->name('surveys.update');
        Route::post('surveys/{survey}/duplicate', [Admin\SurveyController::class, 'duplicate'])->name('surveys.duplicate');
        Route::post('surveys/{survey}/status', [Admin\SurveyController::class, 'status'])->name('surveys.status');
        Route::post('surveys/{survey}/archive', [Admin\SurveyController::class, 'archive'])->name('surveys.archive');
        Route::post('surveys/{survey}/restore', [Admin\SurveyController::class, 'restore'])->name('surveys.restore');
        Route::delete('surveys/{survey}', [Admin\SurveyController::class, 'destroy'])->name('surveys.destroy');
        Route::get('surveys/{survey}/results', [Admin\SurveyController::class, 'results'])->name('surveys.results');
        Route::get('surveys/{survey}/export.xlsx', [Admin\SurveyController::class, 'export'])->name('surveys.export');
        Route::get('surveys/{survey}/pdf', [Admin\SurveyController::class, 'pdf'])->name('surveys.pdf');
        Route::get('surveys/{survey}/pilot', [Admin\SurveyLiveController::class, 'pilot'])->name('surveys.pilot');
        Route::get('surveys/{survey}/screen', [Admin\SurveyLiveController::class, 'screen'])->name('surveys.screen');
        Route::get('surveys/{survey}/live-data', [Admin\SurveyLiveController::class, 'liveData'])->name('surveys.live.data');
        Route::post('surveys/{survey}/live', [Admin\SurveyLiveController::class, 'act'])->name('surveys.live.act');
        Route::post('surveys/{survey}/qa/{qa}', [Admin\SurveyLiveController::class, 'moderate'])->name('surveys.qa.moderate');
        Route::post('surveys/{survey}/responses/{response}/hide', [Admin\SurveyLiveController::class, 'hideResponse'])->name('surveys.responses.hide');
    });
});
