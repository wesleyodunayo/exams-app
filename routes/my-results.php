<?php

use App\Http\Controllers\Candidate\MyResultsController;
use App\Http\Controllers\Candidate\RemarkController;
use Illuminate\Support\Facades\Route;

// Candidates read their own released results with the number and PIN from their exam-day slip,
// or, if they lost the PIN, with a one-time code emailed to the address on record.
Route::prefix('my-results')->name('myresults.')->group(function () {
    Route::get('/', [MyResultsController::class, 'create'])->name('request');
    Route::post('/', [MyResultsController::class, 'pin'])->name('pin');

    // A one-time code by email for staff who lost their PIN. Unavailable while email is switched off.
    Route::middleware('mail.enabled')->group(function () {
        Route::get('email', [MyResultsController::class, 'emailForm'])->name('email');
        Route::post('email', [MyResultsController::class, 'send'])->name('send');
        Route::get('code', [MyResultsController::class, 'verifyForm'])->name('verify');
        Route::post('code', [MyResultsController::class, 'verify'])->name('verify.store');
    });

    Route::get('view', [MyResultsController::class, 'show'])->name('show');
    Route::get('slip/{result}', [MyResultsController::class, 'slip'])->whereNumber('result')->name('slip');
    Route::post('logout', [MyResultsController::class, 'logout'])->name('logout');

    // Ask for a result to be checked (only for a result opened in the current reading session)
    Route::get('remark/{result}', [RemarkController::class, 'create'])->name('remark');
    Route::post('remark/{result}', [RemarkController::class, 'store'])->middleware('throttle:10,1')->name('remark.store');
});
