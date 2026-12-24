<?php

use App\Modules\Identity\Http\Controllers\AccountRequestController;
use App\Modules\Identity\Http\Controllers\RoleController;
use App\Modules\Identity\Http\Controllers\SignupController;
use App\Modules\Identity\Http\Controllers\SsoController;
use App\Modules\Identity\Http\Controllers\UserController;
use App\Modules\Identity\Http\Controllers\UserImportController;
use Illuminate\Support\Facades\Route;

// Sign in with Keycloak (Identity\Support\Sso).
Route::middleware('guest')->group(function () {
    Route::get('auth/sso', [SsoController::class, 'redirect'])->name('sso.redirect');
    Route::get('auth/sso/callback', [SsoController::class, 'callback'])->name('sso.callback');
});
// Keycloak itself calls this (no session, no CSRF token: bootstrap/app.php), checked by its signature.
Route::post('auth/sso/backchannel-logout', [SsoController::class, 'backchannelLogout'])
    ->middleware('throttle:60,1')
    ->name('sso.backchannel-logout');

// Asking for an account of a company: on its own host, or with its code on the shared one.
$signup = function () {
    Route::get('signup', [SignupController::class, 'show'])->middleware('throttle:track-link')->name('show');
    Route::get('signup/start/{request}', [SignupController::class, 'start'])->middleware('throttle:track-link')->name('start');
    Route::middleware('throttle:signup')->group(function () {
        Route::post('signup', [SignupController::class, 'store'])->name('store');
        Route::post('signup/code', [SignupController::class, 'sendCode'])->name('code');
        Route::post('signup/verify', [SignupController::class, 'verify'])->name('verify');
        Route::post('signup/restart', [SignupController::class, 'restart'])->name('restart');
    });
};
Route::middleware('guest')->name('identity.signup.')->group($signup);
Route::middleware('guest')->prefix('t/{code}')->where(['code' => '[0-9]{1,10}'])->name('identity.signup.path.')->group($signup);

Route::middleware(['auth', 'verified'])->name('identity.')->group(function () {
    Route::get('users/import', [UserImportController::class, 'create'])->name('users.import');
    Route::post('users/import', [UserImportController::class, 'store'])->name('users.import.store');
    Route::get('users/import/template', [UserImportController::class, 'template'])->name('users.import.template');
    Route::get('users/export', [UserController::class, 'export'])->name('users.export');
    Route::resource('users', UserController::class)->except(['show', 'destroy']);
    Route::get('account-requests', [AccountRequestController::class, 'index'])->name('account-requests.index');
    Route::put('account-requests/settings', [AccountRequestController::class, 'settings'])->name('account-requests.settings');
    Route::post('account-requests/{accountRequest}/approve', [AccountRequestController::class, 'approve'])->name('account-requests.approve');
    Route::post('account-requests/{accountRequest}/reject', [AccountRequestController::class, 'reject'])->name('account-requests.reject');
    Route::put('roles-matrix', [RoleController::class, 'matrix'])->name('roles.matrix');
    Route::resource('roles', RoleController::class)->except(['show']);
});
