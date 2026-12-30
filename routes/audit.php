<?php

use App\Enums\StaffRight;
use App\Http\Controllers\Audit\AuditLogController;
use App\Http\Controllers\Audit\CandidateHistoryController;
use App\Http\Middleware\EnsureStaffAccountReady;
use App\Http\Middleware\EnsureStaffRight;
use Illuminate\Support\Facades\Route;

// The audit trail is read-only. Whoever has the right to see it sees all of it.
Route::prefix('audit')
    ->name('audit.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::ViewAudit)])
    ->group(function () {
        Route::get('/', [AuditLogController::class, 'index'])->name('index');
        Route::get('export', [AuditLogController::class, 'export'])->name('export');
    });

// One candidate's story: who did what to their registration, and what happened during their exam.
Route::get('registrations/{registration}/history', [CandidateHistoryController::class, 'show'])
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRight::ManageExams, StaffRight::RunSittings, StaffRight::ViewResults)])
    ->name('registrations.history');
