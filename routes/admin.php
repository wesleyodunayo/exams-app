<?php

use App\Enums\StaffRole;
use App\Http\Controllers\Admin\BrandingController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\StaffAccountController;
use App\Http\Controllers\BackupController;
use App\Http\Middleware\EnsureStaffAccountReady;
use App\Http\Middleware\EnsureStaffRight;
use Illuminate\Support\Facades\Route;

// Staff accounts: super admin only
Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', EnsureStaffAccountReady::class, EnsureStaffRight::any(StaffRole::SuperAdmin)])
    ->group(function () {
        Route::get('staff', [StaffAccountController::class, 'index'])->name('staff.index');
        Route::get('staff/create', [StaffAccountController::class, 'create'])->name('staff.create');
        Route::post('staff', [StaffAccountController::class, 'store'])->name('staff.store');
        Route::get('staff/credentials', [StaffAccountController::class, 'showCredentials'])->name('staff.credentials');
        Route::get('staff/{staff}/edit', [StaffAccountController::class, 'edit'])->name('staff.edit');
        Route::put('staff/{staff}', [StaffAccountController::class, 'update'])->name('staff.update');
        Route::post('staff/{staff}/deactivate', [StaffAccountController::class, 'deactivate'])->name('staff.deactivate');
        Route::post('staff/{staff}/reactivate', [StaffAccountController::class, 'reactivate'])->name('staff.reactivate');
        Route::post('staff/{staff}/reset-password', [StaffAccountController::class, 'resetPassword'])->name('staff.reset-password');
        Route::post('staff/{staff}/reset-two-step', [StaffAccountController::class, 'resetTwoStep'])->name('staff.reset-two-step');

        Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::post('settings/reset', [SettingsController::class, 'reset'])->name('settings.reset');

        Route::get('branding', [BrandingController::class, 'edit'])->name('branding.edit');
        Route::put('branding', [BrandingController::class, 'update'])->name('branding.update');

        Route::post('backup', [BackupController::class, 'download'])->middleware('throttle:10,60')->name('backup.download');
        Route::post('backup/restore', [BackupController::class, 'restore'])->middleware('throttle:5,60')->name('backup.restore');
    });
