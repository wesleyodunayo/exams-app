<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Webcam photos and sound clips of candidates are deleted once they are 90 days old (App\Support\Snapshots)
Schedule::command('exams:delete-snapshots')->dailyAt('02:45')->onOneServer()->withoutOverlapping();
