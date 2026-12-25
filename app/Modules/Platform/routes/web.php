<?php

use App\Modules\Platform\Http\Controllers\ActivityLogController;
use App\Modules\Platform\Http\Controllers\AlertSettingsController;
use App\Modules\Platform\Http\Controllers\AppVersionController;
use App\Modules\Platform\Http\Controllers\BackupController;
use App\Modules\Platform\Http\Controllers\CompanyShareController;
use App\Modules\Platform\Http\Controllers\DashboardController;
use App\Modules\Platform\Http\Controllers\ImpersonationController;
use App\Modules\Platform\Http\Controllers\LinkedStaffController;
use App\Modules\Platform\Http\Controllers\PlatformSettingsController;
use App\Modules\Platform\Http\Controllers\SharedSearchController;
use App\Modules\Platform\Http\Controllers\StaffPoolController;
use App\Modules\Platform\Http\Controllers\SwitchCompanyController;
use App\Modules\Platform\Http\Controllers\TenantController;
use App\Modules\Platform\Http\Controllers\TenantModuleController;
use App\Modules\Platform\Http\Controllers\TenantShareController;
use Illuminate\Support\Facades\Route;

// Asked every few minutes by open pages. No session: asking must not keep a sign-in from timing out.
Route::get('app-version', AppVersionController::class)->withoutMiddleware('web')->name('platform.app-version');

// The home page of every signed-in user.
Route::get('dashboard', DashboardController::class)->middleware(['auth', 'verified'])->name('dashboard');

// Of the company being worked in: its activity log, and where it is alerted (LINE, Telegram, e-mail).
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('activity-log', ActivityLogController::class)->name('platform.activity-log');
    Route::get('settings/alerts', [AlertSettingsController::class, 'edit'])->name('platform.alerts.edit');
    Route::put('settings/alerts', [AlertSettingsController::class, 'update'])->name('platform.alerts.update');
    Route::post('settings/alerts/test', [AlertSettingsController::class, 'test'])->name('platform.alerts.test');

    // Sharing data with other companies: what the company shares and receives; issuing and lending
    // between the companies of the checkout group (from the issue/loan form).
    Route::get('settings/shares', [CompanyShareController::class, 'index'])->name('platform.company-shares.index');
    Route::post('settings/shares/{share}', [CompanyShareController::class, 'decide'])->whereNumber('share')->name('platform.company-shares.decide');
    Route::get('shared-search/items', [SharedSearchController::class, 'items'])->name('platform.shared-search.items');
    Route::get('shared-search/elsewhere', [SharedSearchController::class, 'elsewhere'])->name('platform.shared-search.elsewhere');
    Route::get('shared-search/categories', [SharedSearchController::class, 'categories'])->name('platform.shared-search.categories');
    Route::get('shared-search/{company}/{type}/{id}/photo', [SharedSearchController::class, 'photo'])
        ->whereNumber(['company', 'id'])->whereIn('type', ['asset', 'part'])->name('platform.shared-search.photo');
    Route::post('shared-search/requests', [SharedSearchController::class, 'store'])->name('platform.shared-search.request');

    // A person who also works in another company moves there (their own account of that company).
    Route::post('switch-company/{tenant:ulid}', SwitchCompanyController::class)->name('platform.switch-company');
});

Route::middleware(['auth'])->prefix('platform')->name('platform.')->group(function () {
    Route::get('impersonation', [ImpersonationController::class, 'index'])->name('impersonation.index');
    Route::post('impersonation/{tenant:ulid}', [ImpersonationController::class, 'store'])->name('impersonation.store');
    Route::delete('impersonation', [ImpersonationController::class, 'destroy'])->name('impersonation.destroy');

    Route::get('tenants/create', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('tenants', [TenantController::class, 'store'])->name('tenants.store');
    Route::get('tenants/{tenant:ulid}/edit', [TenantController::class, 'edit'])->name('tenants.edit');
    Route::put('tenants/{tenant:ulid}', [TenantController::class, 'update'])->name('tenants.update');
    // Only a company whose paid period has ended; soft delete, brought back from the "deleted" tab.
    Route::delete('tenants/{tenant:ulid}', [TenantController::class, 'destroy'])->name('tenants.destroy');
    Route::post('tenants/{tenant:ulid}/restore', [TenantController::class, 'restore'])->withTrashed()->name('tenants.restore');

    Route::get('tenants/{tenant:ulid}/modules', [TenantModuleController::class, 'edit'])->name('tenants.modules.edit');
    Route::put('tenants/{tenant:ulid}/modules', [TenantModuleController::class, 'update'])->name('tenants.modules.update');

    Route::get('tenants/{tenant:ulid}/shares', [TenantShareController::class, 'edit'])->name('tenants.shares.edit');
    Route::put('tenants/{tenant:ulid}/shares/{viewer:ulid}', [TenantShareController::class, 'update'])->withoutScopedBindings()->name('tenants.shares.update');
    Route::post('tenants/{tenant:ulid}/shares/{share}/revoke', [TenantShareController::class, 'revoke'])->whereNumber('share')->name('tenants.shares.revoke');

    // Which companies each person works in (their own and linked accounts).
    Route::get('linked-staff', [LinkedStaffController::class, 'index'])->name('linked-staff.index');
    Route::put('linked-staff', [LinkedStaffController::class, 'updateMany'])->name('linked-staff.update-many');
    Route::put('linked-staff/{user}/{tenant:ulid}', [LinkedStaffController::class, 'update'])->whereNumber('user')->name('linked-staff.update');
    Route::post('staff-pools', [StaffPoolController::class, 'store'])->name('staff-pools.store');
    Route::put('staff-pools/{pool}', [StaffPoolController::class, 'update'])->whereNumber('pool')->name('staff-pools.update');
    Route::delete('staff-pools/{pool}', [StaffPoolController::class, 'destroy'])->whereNumber('pool')->name('staff-pools.destroy');

    Route::get('settings', [PlatformSettingsController::class, 'edit'])->name('settings.edit');
    Route::put('settings', [PlatformSettingsController::class, 'update'])->name('settings.update');

    // The platform's backups (superadmin only, BackupController).
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::put('backups', [BackupController::class, 'update'])->name('backups.update');
    Route::post('backups/run', [BackupController::class, 'run'])->name('backups.run');
    Route::get('backups/{file}', [BackupController::class, 'download'])->where('file', '[A-Za-z0-9._-]+\.zip')->name('backups.download');
});
