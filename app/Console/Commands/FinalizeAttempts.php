<?php

namespace App\Console\Commands;

use App\Services\AttemptService;
use Illuminate\Console\Command;

/**
 * The same clean-up the results page offers with its "Submit unfinished exams" button, and that
 * releasing results and closing a sitting do by themselves, for use from a shell or a scheduler.
 */
class FinalizeAttempts extends Command
{
    protected $signature = 'exams:finalize-attempts';

    protected $description = 'Submit exams that were left unfinished after their sitting ended (for example a candidate whose computer died).';

    public function handle(AttemptService $service): int
    {
        $count = $service->finishAbandoned();

        $this->info("{$count} unfinished attempt(s) submitted.");

        return self::SUCCESS;
    }
}
