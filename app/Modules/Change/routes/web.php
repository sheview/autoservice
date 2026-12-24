<?php

use App\Modules\Change\Http\Controllers\ChangeController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'module:change'])->name('change.')->group(function () {
    Route::resource('changes', ChangeController::class)->except(['destroy']);
    Route::post('changes/{change}/move', [ChangeController::class, 'move'])->name('changes.move');
});
