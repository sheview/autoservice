<?php

use App\Modules\Contract\Http\Controllers\ContractAssetController;
use App\Modules\Contract\Http\Controllers\ContractController;
use App\Modules\Contract\Http\Controllers\ContractDocumentController;
use App\Modules\Contract\Http\Controllers\ContractImportController;
use App\Modules\Contract\Http\Controllers\ContractMemberController;
use App\Modules\Contract\Http\Controllers\CustomerAttachmentController;
use App\Modules\Contract\Http\Controllers\CustomerController;
use App\Modules\Contract\Http\Controllers\CustomerImportController;
use App\Modules\Contract\Http\Controllers\CustomerSiteController;
use App\Modules\Contract\Http\Controllers\QuickAddController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'module:contract'])->name('contract.')->group(function () {
    // Added from the form that opens a ticket, without leaving it.
    Route::post('customers/quick', [QuickAddController::class, 'customer'])->name('quick.customer');
    Route::post('contracts/quick', [QuickAddController::class, 'contract'])->name('quick.contract');

    // Before the resource, so "export" / "import" are not taken as a customer id.
    Route::get('customers/export', [CustomerController::class, 'export'])->name('customers.export');
    Route::get('customers/import', [CustomerImportController::class, 'create'])->name('customers.import');
    Route::post('customers/import', [CustomerImportController::class, 'store'])->name('customers.import.store');
    Route::get('customers/import/template', [CustomerImportController::class, 'template'])->name('customers.import.template');
    Route::resource('customers', CustomerController::class)->except(['show']);
    Route::post('customers/{customer}/attachments', [CustomerAttachmentController::class, 'store'])->name('customers.attachments.store');
    Route::get('customers/{customer}/attachments/{attachment}', [CustomerAttachmentController::class, 'show'])
        ->whereNumber('attachment')->name('customers.attachments.show');
    Route::delete('customers/{customer}/attachments/{attachment}', [CustomerAttachmentController::class, 'destroy'])
        ->whereNumber('attachment')->name('customers.attachments.destroy');

    Route::post('customers/{customer}/sites', [CustomerSiteController::class, 'store'])->name('customers.sites.store');
    Route::put('customers/{customer}/sites/{site}', [CustomerSiteController::class, 'update'])->whereNumber('site')->name('customers.sites.update');
    Route::delete('customers/{customer}/sites/{site}', [CustomerSiteController::class, 'destroy'])->whereNumber('site')->name('customers.sites.destroy');

    // Before the resource, so "export" / "import" are not taken as a contract id.
    Route::get('contracts/export', [ContractController::class, 'export'])->name('contracts.export');
    Route::get('contracts/import', [ContractImportController::class, 'create'])->name('contracts.import');
    Route::post('contracts/import', [ContractImportController::class, 'store'])->name('contracts.import.store');
    Route::get('contracts/import/template', [ContractImportController::class, 'template'])->name('contracts.import.template');
    Route::resource('contracts', ContractController::class);

    Route::post('contracts/{contract}/assets', [ContractAssetController::class, 'store'])->name('contracts.assets.store');
    Route::delete('contracts/{contract}/assets/{asset}', [ContractAssetController::class, 'destroy'])
        ->whereNumber('asset')->name('contracts.assets.destroy');

    Route::put('contracts/{contract}/members', [ContractMemberController::class, 'update'])->name('contracts.members.update');

    Route::post('contracts/{contract}/documents', [ContractDocumentController::class, 'store'])->name('contracts.documents.store');
    Route::get('contracts/{contract}/documents/{document}', [ContractDocumentController::class, 'show'])
        ->whereNumber('document')->name('contracts.documents.show');
    Route::delete('contracts/{contract}/documents/{document}', [ContractDocumentController::class, 'destroy'])
        ->whereNumber('document')->name('contracts.documents.destroy');
});
