<?php

declare(strict_types=1);

use App\Http\Controllers\BackupController;
use App\Models\Intake;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('front-door', ['intake' => Intake::currentlyOpen()]);
})->name('home');

// The nightly backup job (.github/workflows/backup.yml) fetches an encrypted backup here with BACKUP_TOKEN
Route::get('/backup/pull', [BackupController::class, 'pull'])->middleware('throttle:10,60')->name('backup.pull');

require __DIR__.'/candidate.php';
require __DIR__.'/staff.php';
require __DIR__.'/intern.php';
require __DIR__.'/my-results.php';
require __DIR__.'/practice.php';
