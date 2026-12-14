<?php

use App\Http\Controllers\PracticeController;
use Illuminate\Support\Facades\Route;

// A practice exam on the real exam page, open to anyone. It keeps everything in the session and never touches the database.
Route::prefix('practice')->name('practice.')->middleware('throttle:120,1')->group(function () {
    Route::get('/', [PracticeController::class, 'index'])->name('index');
    Route::post('start', [PracticeController::class, 'start'])->name('start');
    Route::get('take', [PracticeController::class, 'take'])->name('take');
    Route::post('take/section', [PracticeController::class, 'begin'])->name('begin');
    Route::post('take/answer', [PracticeController::class, 'answer'])->name('answer');
    Route::post('take/next', [PracticeController::class, 'next'])->name('next');
    Route::post('take/event', [PracticeController::class, 'event'])->name('event');
    Route::get('take/state', [PracticeController::class, 'state'])->name('state');
    Route::get('finished', [PracticeController::class, 'finished'])->name('finished');
});
