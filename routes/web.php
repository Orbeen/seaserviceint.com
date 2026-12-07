<?php

use App\Http\Controllers\AnalyzerController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\FinderController;
use App\Http\Controllers\GmailConnectController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\KeywordController;
use App\Http\Controllers\KeywordResearchController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\OneOffEmailController;
use App\Http\Controllers\ReplyController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
});

// Public: the link at the bottom of every sequence email. CSRF-exempt (bootstrap/app.php) for one-click unsubscribe.
Route::middleware('throttle:10,1')->group(function () {
    Route::get('/unsubscribe/{token}', [UnsubscribeController::class, 'show'])->name('unsubscribe');
    Route::post('/unsubscribe/{token}', [UnsubscribeController::class, 'store']);
});

// Public: linked from the Google sign-in (OAuth consent) screen.
Route::view('/privacy', 'privacy')->name('privacy');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');
    Route::get('/leads/export', [LeadController::class, 'export'])->name('leads.export');
    Route::get('/leads/template', [LeadController::class, 'template'])->name('leads.template');
    Route::post('/leads/import', [LeadController::class, 'import'])->name('leads.import');
    Route::post('/vessels', [LeadController::class, 'storeVessel'])->name('vessels.store');
    Route::put('/vessels/{call}/eta', [LeadController::class, 'updateEta'])->name('vessels.eta');
    Route::delete('/leads/bounced', [LeadController::class, 'destroyBounced'])->name('leads.destroyBounced');
    Route::get('/leads/{lead}', [LeadController::class, 'show'])->name('leads.show');
    Route::delete('/leads/{lead}', [LeadController::class, 'destroy'])->name('leads.destroy');
    Route::post('/leads/{lead}/stop', [LeadController::class, 'stop'])->name('leads.stop');
    Route::put('/leads/{lead}/contact', [LeadController::class, 'updateContact'])->name('leads.contact');

    Route::post('/messages/{message}/retry', [MessageController::class, 'retry'])->name('messages.retry');
    Route::post('/messages/{message}/mark-sent', [MessageController::class, 'markSent'])->name('messages.markSent');
    Route::put('/messages/{message}/text', [MessageController::class, 'updateText'])->name('messages.text');
    Route::delete('/messages/{message}/text', [MessageController::class, 'resetText']);

    Route::post('/emails', [OneOffEmailController::class, 'store'])->name('emails.store');

    Route::get('/keywords', [KeywordController::class, 'index'])->name('keywords.index');
    Route::post('/keywords', [KeywordController::class, 'store'])->name('keywords.store');
    Route::delete('/keywords', [KeywordController::class, 'destroy'])->name('keywords.destroy');
    Route::post('/keywords/urgent', [KeywordController::class, 'urgent'])->name('keywords.urgent');
    Route::get('/keywords/state', [KeywordController::class, 'state'])->name('keywords.state');
    Route::get('/keywords-kpi', [KeywordController::class, 'kpi'])->name('keywords.kpi');
    Route::post('/keywords/{keyword}/search', [KeywordController::class, 'search'])->name('keywords.search');
    Route::post('/keywords/runs/{run}/results', [KeywordController::class, 'results'])->name('keywords.results');
    Route::post('/keywords/runs/{run}/control', [KeywordController::class, 'control'])->name('keywords.control');
    Route::delete('/keywords/runs/{run}', [KeywordController::class, 'destroy'])->name('keywords.runs.destroy');
    Route::get('/keywords/research', [KeywordResearchController::class, 'index'])->name('keywords.research.index');
    Route::middleware('throttle:120,1')->group(function () {
        Route::post('/keywords/research/suggest', [KeywordResearchController::class, 'suggest'])->name('keywords.research.suggest');
        Route::post('/keywords/research/site', [KeywordResearchController::class, 'site'])->name('keywords.research.site');
        Route::post('/keywords/research/geo', [KeywordResearchController::class, 'geo'])->name('keywords.research.geo');
        Route::post('/keywords/research/known', [KeywordResearchController::class, 'known'])->name('keywords.research.known');
    });

    Route::get('/email-finder', [FinderController::class, 'index'])->name('finder.index');
    Route::post('/email-finder', [FinderController::class, 'store'])->name('finder.store');
    Route::put('/email-finder/names', [FinderController::class, 'names'])->name('finder.names');
    Route::get('/analyzer', [AnalyzerController::class, 'index'])->name('analyzer.index');
    Route::post('/analyzer', [AnalyzerController::class, 'store'])->name('analyzer.store');
    Route::post('/analyzer/bulk', [AnalyzerController::class, 'bulk'])->name('analyzer.bulk');
    Route::post('/analyzer/check', [AnalyzerController::class, 'checkList'])->name('analyzer.check');
    Route::post('/analyzer/csv', [AnalyzerController::class, 'csv'])->name('analyzer.csv');
    Route::patch('/analyzer/{site}', [AnalyzerController::class, 'update'])->name('analyzer.update');
    Route::get('/analyzer-kpi', [AnalyzerController::class, 'kpi'])->name('analyzer.kpi');
    Route::put('/settings/analyzer', [AnalyzerController::class, 'settings'])->name('analyzer.settings');

    Route::get('/inbox', [InboxController::class, 'home'])->name('inbox');
    Route::get('/inbox/{mailbox}', [InboxController::class, 'index'])->name('inbox.index');
    Route::get('/inbox/{mailbox}/read/{id}', [InboxController::class, 'show'])->name('inbox.show');

    Route::redirect('/replies', '/inbox'); // the old Replies menu
    Route::get('/replies/{lead}', [ReplyController::class, 'show'])->name('replies.show');
    Route::post('/replies/{lead}', [ReplyController::class, 'store'])->name('replies.store');
    Route::post('/replies/{lead}/unsubscribe', [ReplyController::class, 'unsubscribe'])->name('replies.unsubscribe');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::get('/settings/sequences/{department}', [SettingsController::class, 'edit'])->name('settings.sequence');
    Route::put('/settings/sequences/{department}', [SettingsController::class, 'update'])->name('settings.sequence.update');
    Route::get('/settings/phase-2', [SettingsController::class, 'editPhase2'])->name('settings.phase2');
    Route::put('/settings/phase-2', [SettingsController::class, 'updatePhase2'])->name('settings.phase2.update');
    Route::get('/settings/other', [SettingsController::class, 'other'])->name('settings.other');
    Route::put('/settings/other', [SettingsController::class, 'updateOther'])->name('settings.other.update');
    Route::post('/settings/mailboxes/{mailbox}/test', [SettingsController::class, 'testMailbox'])->name('settings.test');

    Route::post('/settings/users', [UserController::class, 'store'])->name('users.store');
    Route::post('/departments', [DepartmentController::class, 'store'])->name('departments.store');
    Route::put('/departments/{department}', [DepartmentController::class, 'update'])->name('departments.update');
    Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->name('departments.destroy');

    Route::get('/gmail/connect', [GmailConnectController::class, 'connect'])->name('gmail.connect');
    Route::get('/gmail/callback', [GmailConnectController::class, 'callback'])->name('gmail.callback');
});
