<?php

namespace App\Console\Commands;

use App\Services\AttemptService;
use App\Support\HallResults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * On the exam-hall computer, after the exam: write the results file to carry back to the online
 * site. Exams left unfinished after their sitting ended are handed in first.
 */
class HallResultsExport extends Command
{
    protected $signature = 'exams:hall-results
        {--path= : Where to save it (a folder or a file name; the current folder if left out)}
        {--force : Save it even though some candidates are still writing}';

    protected $description = 'Save the exam-hall results to take back to the online site';

    public function handle(AttemptService $attempts): int
    {
        $finished = $attempts->finishAbandoned();
        if ($finished > 0) {
            $this->line("{$finished} unfinished exam(s) from sittings that have ended were handed in.");
        }

        $writing = DB::table('attempts')->where('status', 'in_progress')->count();
        if ($writing > 0 && ! $this->option('force')) {
            $this->error("{$writing} candidate(s) are still writing. Wait until their sitting has ended, or run the command again with --force.");

            return self::FAILURE;
        }

        try {
            $export = HallResults::export();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $target = (string) ($this->option('path') ?: getcwd());
        if (is_dir($target)) {
            $target = rtrim($target, '/\\').DIRECTORY_SEPARATOR.HallResults::fileName($export['exam_title']);
        }

        if (! @rename($export['path'], $target) && ! (@copy($export['path'], $target) && @unlink($export['path']))) {
            @unlink($export['path']);
            $this->error("Could not save the results to {$target}.");

            return self::FAILURE;
        }

        $this->info("Saved {$target}");
        $this->line("{$export['attempts']} attempt(s) and {$export['results']} result(s) for {$export['exam_title']}, sealed with the hall key.");
        $this->line('Upload it on the exam\'s page online, under "At the exam hall".');

        return self::SUCCESS;
    }
}
