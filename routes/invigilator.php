<?php

use App\Enums\StaffRight;
use App\Http\Controllers\Invigilator\CheckInController;
use App\Http\Controllers\Invigilator\LiveSittingController;
use App\Http\Controllers\Invigilator\SnapshotController;
use App\Http\Controllers\Invigilator\SoundClipController;
use App\Http\Controllers\Invigilator\TimeGrantController;
use App\Http\Middleware\EnsureExamNotInHall;
use App\Http\Middleware\EnsureStaffAccountReady;
use App\Http\Middleware\EnsureStaffRight;
use Illuminate\Support\Facades\Route;

Route::prefix('invigilator')
    ->name('invigilator.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::RunSittings), EnsureExamNotInHall::class])
    ->group(function () {
        Route::get('sittings', [CheckInController::class, 'index'])->name('sittings.index');
        Route::get('sittings/{sitting}', [CheckInController::class, 'show'])->name('sittings.show');
        Route::post('sittings/{sitting}/admit-all', [CheckInController::class, 'admitAll'])->name('sittings.admit-all');

        // Who is writing, who has lost touch, and how much time everyone has left
        Route::get('sittings/{sitting}/live', [LiveSittingController::class, 'show'])->name('sittings.live');
        Route::get('sittings/{sitting}/live/board', [LiveSittingController::class, 'board'])->name('sittings.live.board');

        // When something goes wrong during a sitting
        Route::post('sittings/{sitting}/pause', [TimeGrantController::class, 'pause'])->name('sittings.pause');
        Route::post('sittings/{sitting}/resume', [TimeGrantController::class, 'resume'])->name('sittings.resume');
        Route::post('sittings/{sitting}/give-back', [TimeGrantController::class, 'giveAll'])->name('sittings.give-back');
        Route::get('registrations/{registration}/time', [TimeGrantController::class, 'create'])->name('time.create');
        Route::post('registrations/{registration}/time', [TimeGrantController::class, 'store'])->name('time.store');

        Route::get('registrations/{registration}/slip', [CheckInController::class, 'slip'])->name('slip');
        Route::post('registrations/{registration}/check-in', [CheckInController::class, 'checkIn'])->name('check-in');
        Route::post('registrations/{registration}/admit', [CheckInController::class, 'admit'])->name('admit');
        Route::post('registrations/{registration}/revoke', [CheckInController::class, 'revoke'])->name('revoke');
        Route::post('registrations/{registration}/reissue-pin', [CheckInController::class, 'reissuePin'])->name('reissue-pin');
        Route::post('registrations/{registration}/unlock', [CheckInController::class, 'unlock'])->name('unlock');
        Route::post('registrations/{registration}/undo-check-in', [CheckInController::class, 'undoCheckIn'])->name('undo-check-in');
        Route::post('registrations/{registration}/absent', [CheckInController::class, 'markAbsent'])->name('absent');
    });

// Photos and sound clips: in the live view, and on the attempt page for those who manage results or take marks off
Route::prefix('invigilator')
    ->name('invigilator.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::RunSittings, StaffRight::ManageResults, StaffRight::DeductMarks), EnsureExamNotInHall::class])
    ->group(function () {
        Route::get('snapshots/{snapshot}', SnapshotController::class)->name('snapshot');
        Route::get('sound-clips/{clip}', SoundClipController::class)->name('sound-clip');
    });
