<?php

use App\Modules\Problem\Http\Controllers\ProblemController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'verified', 'module:problem'])->name('problem.')->group(function () {
    Route::resource('problems', ProblemController::class)->except(['destroy']);
    Route::put('problems/{problem}/analysis', [ProblemController::class, 'analysis'])->name('problems.analysis');
    Route::post('problems/{problem}/move', [ProblemController::class, 'move'])->name('problems.move');
    Route::post('problems/{problem}/comments', [ProblemController::class, 'comment'])->name('problems.comments.store');
    Route::post('problems/{problem}/tickets', [ProblemController::class, 'linkTicket'])->name('problems.tickets.store');
    Route::delete('problems/{problem}/tickets/{ticket}', [ProblemController::class, 'unlinkTicket'])->name('problems.tickets.destroy');
});
