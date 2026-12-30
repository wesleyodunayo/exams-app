<?php

namespace App\Console\Commands;

use App\Support\HallPackage;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the exam-hall computer holds and how its exam is going, as one line of JSON for the
 * ExamSphere Exam Hall window.
 */
class HallStatus extends Command
{
    protected $signature = 'exams:hall-status';

    protected $description = 'Show what the exam-hall computer holds, for the ExamSphere Exam Hall window';

    public function handle(): int
    {
        $state = HallPackage::state();
        $seated = DB::table('exam_registrations')->whereNotNull('exam_session_id')->where('status', '!=', 'removed');
        $attempts = DB::table('attempts')->where('status', '!=', 'void');

        $candidates = (clone $seated)->count();
        $writing = (clone $attempts)->where('status', 'in_progress')->distinct()->count('exam_registration_id');
        $started = (clone $attempts)->distinct()->count('exam_registration_id');

        $this->line(json_encode([
            'exam' => $state['exam_title'] ?? null,
            'organisation' => $state['organisation'] ?? null,
            'timezone' => $state['timezone'] ?? null,
            'candidates' => $candidates,
            'writing' => $writing,
            'finished' => $started - $writing,
            'waiting' => max(0, $candidates - $started),
            'sittings' => DB::table('exam_sessions')->orderBy('starts_at')->get(['name', 'starts_at', 'ends_at'])
                ->map(fn (object $sitting) => $sitting->name.', '.Carbon::parse($sitting->starts_at)->format('D j M, g:i A').' to '.Carbon::parse($sitting->ends_at)->format('g:i A'))->all(),
            'unsaved' => HallPackage::hasAnswersNotTakenBack(),
            'saved_at' => isset($state['results_exported_at']) ? Carbon::parse($state['results_exported_at'])->format('D j M, g:i A') : null,
        ], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
