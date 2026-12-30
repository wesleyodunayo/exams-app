<?php

use App\Http\Controllers\Prep\AttemptController;
use App\Http\Controllers\Prep\BuyController;
use App\Http\Controllers\Prep\HomeController;
use App\Http\Controllers\Prep\JoinController;
use App\Http\Controllers\Prep\LoginController;
use App\Http\Controllers\Prep\PasswordResetController;
use App\Http\Middleware\EnsurePrepStudentActive;
use Illuminate\Support\Facades\Route;

// Practice tests (an add-on): students join with an access code they bought, then sign in with email and password
Route::prefix('practice-tests')->name('prep.')->middleware('add-on:practice_tests')->group(function () {
    Route::get('join', [JoinController::class, 'create'])->name('join');
    Route::post('join', [JoinController::class, 'store'])->middleware('throttle:20,1')->name('join.store');
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');

    // A link by email to choose a new password, while the organisation sends email
    Route::middleware('mail.enabled')->group(function () {
        Route::get('forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
        Route::post('forgot-password', [PasswordResetController::class, 'send'])->middleware('throttle:5,1')->name('password.email');
        Route::get('reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
        Route::post('reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
    });

    Route::middleware(['auth:prep', EnsurePrepStudentActive::class])->group(function () {
        Route::post('logout', [LoginController::class, 'destroy'])->name('logout');
        Route::get('/', [HomeController::class, 'show'])->name('home');
        Route::post('codes', [HomeController::class, 'redeem'])->middleware('throttle:20,1')->name('codes.redeem');
        Route::post('buy/{package}', [BuyController::class, 'start'])->middleware('throttle:10,1')->name('buy');
        Route::get('buy/return', [BuyController::class, 'return'])->name('buy.return');

        Route::post('tests/{test}/start', [AttemptController::class, 'start'])->name('tests.start');
        Route::get('attempts/{attempt}', [AttemptController::class, 'show'])->name('attempts.show');
        Route::post('attempts/{attempt}/answer', [AttemptController::class, 'answer'])->name('attempts.answer');
        Route::post('attempts/{attempt}/finish', [AttemptController::class, 'finish'])->name('attempts.finish');
        Route::get('attempts/{attempt}/result', [AttemptController::class, 'result'])->name('attempts.result');

        Route::get('images/questions/{question}', [AttemptController::class, 'questionImage'])->name('image.question');
        Route::get('images/options/{option}', [AttemptController::class, 'optionImage'])->name('image.option');
    });
});
