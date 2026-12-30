<?php

use App\Enums\StaffRight;
use App\Http\Controllers\Results\DeductionController;
use App\Http\Controllers\Results\ResultController;
use App\Http\Middleware\EnsureStaffAccountReady;
use App\Http\Middleware\EnsureStaffRight;
use Illuminate\Support\Facades\Route;

// Taking marks off a result: whoever has the right
Route::prefix('results')
    ->name('results.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::DeductMarks)])
    ->group(function () {
        Route::post('{result}/deductions', [DeductionController::class, 'store'])->whereNumber('result')->name('deductions.store');
        Route::post('deductions/{deduction}/cancel', [DeductionController::class, 'cancel'])->name('deductions.cancel');
    });

// Results: reading, exporting and printing them, and managing them.
Route::prefix('results')
    ->name('results.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::ViewResults)])
    ->group(function () {
        Route::get('/', [ResultController::class, 'index'])->name('index');
        Route::get('exams/{exam}', [ResultController::class, 'show'])->name('exams.show');
        Route::get('exams/{exam}/export', [ResultController::class, 'export'])->name('exams.export');
        Route::get('exams/{exam}/print', [ResultController::class, 'print'])->name('exams.print');

        // One attempt, with what happened during it: also for those who take marks off
        Route::get('attempts/{attempt}', [ResultController::class, 'attempt'])
            ->middleware(EnsureStaffRight::any(StaffRight::ManageResults, StaffRight::DeductMarks))->name('attempts.show');

        Route::middleware(EnsureStaffRight::any(StaffRight::ManageResults))->group(function () {
            Route::get('exams/{exam}/analysis', [ResultController::class, 'analysis'])->name('exams.analysis');
            Route::post('exams/{exam}/release', [ResultController::class, 'release'])->name('exams.release');
            Route::post('exams/{exam}/finish-unfinished', [ResultController::class, 'finishUnfinished'])->name('exams.finish-unfinished');
            Route::post('exams/{exam}/withdraw', [ResultController::class, 'withdraw'])->name('exams.withdraw');

            // Sends email to candidates, so it is blocked while email is switched off.
            Route::post('exams/{exam}/notify', [ResultController::class, 'notify'])
                ->middleware('mail.enabled')
                ->name('exams.notify');

            Route::post('exams/{exam}/recalculate', [ResultController::class, 'recalculate'])->name('exams.recalculate');
            Route::get('exams/{exam}/slips', [ResultController::class, 'slips'])->name('exams.slips');
            Route::get('slips/{result}', [ResultController::class, 'slip'])->name('slip');
            Route::post('penalties/{result}/waive', [ResultController::class, 'waivePenalty'])->name('penalty.waive');
        });
    });
