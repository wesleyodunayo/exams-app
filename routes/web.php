<?php

declare(strict_types=1);

use App\Http\Controllers\BackupController;
use App\Http\Controllers\BrandingLogoController;
use App\Models\Intake;
use App\Support\Settings;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    $applicantPortal = Settings::on('features.applicant_portal');

    return view('front-door', ['applicantPortal' => $applicantPortal, 'intake' => $applicantPortal ? Intake::currentlyOpen() : null]);
})->name('home');

Route::get('/branding/logo', BrandingLogoController::class)->name('branding.logo');

// The nightly backup job (.github/workflows/backup.yml) fetches an encrypted backup here with BACKUP_TOKEN
Route::get('/backup/pull', [BackupController::class, 'pull'])->middleware('throttle:10,60')->name('backup.pull');

require __DIR__.'/candidate.php';
require __DIR__.'/staff.php';
require __DIR__.'/intern.php';
require __DIR__.'/prep.php';
require __DIR__.'/my-results.php';
require __DIR__.'/practice.php';
