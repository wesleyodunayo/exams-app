<?php

use App\Http\Controllers\QuestionImageController;
use App\Http\Controllers\Staff\AccountController;
use App\Http\Controllers\Staff\StaffDashboardController;
use App\Http\Controllers\Staff\StaffLoginController;
use App\Http\Controllers\Staff\TwoStepController;
use App\Http\Middleware\EnsureStaffAccountReady;
use Illuminate\Support\Facades\Route;

// Staff sign-in (email and password). The route must be named "login" so Laravel's
// "auth" middleware knows where to send signed-out staff.
Route::get('login', [StaffLoginController::class, 'create'])->name('login');
Route::post('login', [StaffLoginController::class, 'store'])->name('login.store');

Route::middleware(['auth', EnsureStaffAccountReady::class])->group(function () {
    Route::post('logout', [StaffLoginController::class, 'destroy'])->name('logout');
    Route::get('staff', [StaffDashboardController::class, 'show'])->name('staff.dashboard');

    // Own password (also where staff are sent if they must change it)
    Route::get('account/password', [AccountController::class, 'edit'])->name('account.password.edit');
    Route::put('account/password', [AccountController::class, 'update'])->name('account.password.update');

    // Two-step sign-in: the code from their phone, and setting it up
    Route::get('two-step', [TwoStepController::class, 'challenge'])->name('two-step.challenge');
    Route::post('two-step', [TwoStepController::class, 'verify'])->name('two-step.verify');
    Route::get('two-step/setup', [TwoStepController::class, 'setup'])->name('two-step.setup');
    Route::post('two-step/setup', [TwoStepController::class, 'confirm'])->name('two-step.confirm');
    Route::get('two-step/recovery-codes', [TwoStepController::class, 'recoveryCodes'])->name('two-step.recovery-codes');
    Route::delete('two-step', [TwoStepController::class, 'destroy'])->name('two-step.destroy');

    // Pictures on questions and answer options, for staff who may see the question (the controller checks)
    Route::get('question-images/questions/{question}', [QuestionImageController::class, 'staffQuestion'])->name('question-images.question');
    Route::get('question-images/options/{option}', [QuestionImageController::class, 'staffOption'])->name('question-images.option');
});

// Per-role areas
require __DIR__.'/officer.php';
require __DIR__.'/bank.php';
require __DIR__.'/invigilator.php';
require __DIR__.'/results.php';
require __DIR__.'/admin.php';
require __DIR__.'/audit.php';
require __DIR__.'/appeals.php';
