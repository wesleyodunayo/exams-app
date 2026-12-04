<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Services\ResultNotifier;
use App\Support\MailBudget;
use App\Support\MailGate;
use Illuminate\Console\Command;

class NotifyResults extends Command
{
    protected $signature = 'exams:notify-results {exam : The exam id}';

    protected $description = 'Email candidates that the released results of an exam are ready (skips anyone already told)';

    public function handle(ResultNotifier $notifier): int
    {
        if (! MailGate::enabled()) {
            $this->error('Email is switched off. Turn on "Send emails from the system" in System settings first.');

            return self::FAILURE;
        }

        $exam = Exam::find($this->argument('exam'));

        if (! $exam) {
            $this->error('No exam with that id.');

            return self::FAILURE;
        }

        if (! $exam->results_released_at) {
            $this->error('This exam\'s results have not been released.');

            return self::FAILURE;
        }

        if ($exam->result_release === 'hidden') {
            $this->warn('This exam is set to show candidates nothing, so nobody is emailed.');

            return self::SUCCESS;
        }

        $done = $notifier->notify($exam);
        $this->info("Sent {$done['sent']}, failed {$done['failed']}, no email address {$done['no_email']}.");

        if ($done['held']) {
            $this->warn('Stopped at today\'s "Bulk emails per day" limit. Run this again after '.MailBudget::resetsAtLabel().' to email the rest.');
        }

        return $done['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
