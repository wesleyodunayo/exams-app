<?php

use App\Enums\StaffRight;
use App\Http\Controllers\Results\AppealController;
use App\Http\Controllers\Results\KeyCorrectionController;
use App\Http\Middleware\EnsureStaffAccountReady;
use App\Http\Middleware\EnsureStaffRight;
use Illuminate\Support\Facades\Route;

// Remarks: candidates ask for a result to be checked, and the exam office decides.
// Those who decide remarks act; anyone who sees results can read.
Route::middleware(['auth', EnsureStaffAccountReady::class])->group(function () {
    Route::prefix('remarks')
        ->name('appeals.')
        ->middleware(EnsureStaffRight::any(StaffRight::ViewResults))
        ->group(function () {
            Route::get('/', [AppealController::class, 'index'])->name('index');

            Route::middleware(EnsureStaffRight::any(StaffRight::DecideRemarks))->group(function () {
                Route::get('new/{registration}', [AppealController::class, 'create'])->name('create');
                Route::post('new/{registration}', [AppealController::class, 'store'])->name('store');
                Route::post('{appeal}/start', [AppealController::class, 'start'])->name('start');
                Route::post('{appeal}/rescore', [AppealController::class, 'rescore'])->name('rescore');
                Route::post('{appeal}/decide', [AppealController::class, 'decide'])->name('decide');
            });

            Route::get('{appeal}', [AppealController::class, 'show'])->name('show');
        });

    // Correcting an answer key for one exam
    Route::prefix('results/exams/{exam}/keycorrection')
        ->name('results.exams.keycorrection')
        ->middleware(EnsureStaffRight::any(StaffRight::ManageResults))
        ->group(function () {
            Route::get('/', [KeyCorrectionController::class, 'create']);
            Route::post('preview', [KeyCorrectionController::class, 'preview'])->name('.preview');
            Route::post('/', [KeyCorrectionController::class, 'apply'])->name('.apply');
        });
});
