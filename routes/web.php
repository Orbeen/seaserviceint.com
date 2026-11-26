<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GmailConnectController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\ReplyController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\UnsubscribeController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
});

// Public: the link at the bottom of every sequence email (controller added with the unsubscribe page).
Route::get('/unsubscribe/{token}', [UnsubscribeController::class, 'show'])->name('unsubscribe');

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('/leads', [LeadController::class, 'index'])->name('leads.index');
    Route::post('/leads', [LeadController::class, 'store'])->name('leads.store');

    Route::get('/replies', [ReplyController::class, 'index'])->name('replies.index');
    Route::get('/replies/{lead}', [ReplyController::class, 'show'])->name('replies.show');
    Route::post('/replies/{lead}', [ReplyController::class, 'store'])->name('replies.store');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

    Route::get('/gmail/connect', [GmailConnectController::class, 'connect'])->name('gmail.connect');
    Route::get('/gmail/callback', [GmailConnectController::class, 'callback'])->name('gmail.callback');
});
