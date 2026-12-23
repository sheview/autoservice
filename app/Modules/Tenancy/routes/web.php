<?php

use App\Modules\Tenancy\Http\Controllers\BranchController;
use App\Modules\Tenancy\Http\Controllers\CompanyProfileController;
use App\Modules\Tenancy\Http\Controllers\DepartmentController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified'])->name('tenancy.')->group(function () {
    Route::get('company', [CompanyProfileController::class, 'edit'])->name('company.edit');
    Route::put('company', [CompanyProfileController::class, 'update'])->name('company.update');
    Route::get('company/logo', [CompanyProfileController::class, 'logo'])->name('company.logo');
    Route::resource('branches', BranchController::class)->except(['show']);
    Route::resource('departments', DepartmentController::class)->only(['index', 'store', 'update', 'destroy']);
});
