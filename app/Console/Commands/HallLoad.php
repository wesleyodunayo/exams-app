<?php

namespace App\Console\Commands;

use App\Support\HallPackage;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * On the exam-hall computer: replace everything in its database with the exam in a hall package,
 * downloaded from the online site and carried over on a flash drive.
 */
class HallLoad extends Command
{
    protected $signature = 'exams:hall-load
        {file : The .examhall package from the online site}
        {--key= : The hall key shown on the exam\'s page online (taken from HALL_KEY, or asked for, if left out)}
        {--force : Load it even though this computer still holds answers that have not been taken back}';

    protected $description = 'Load an exam onto the exam-hall computer from its hall package';

    public function handle(): int
    {
        $file = (string) $this->argument('file');

        if (! is_file($file)) {
            $this->error("There is no file at {$file}.");

            return self::FAILURE;
        }

        if (! $this->option('force') && HallPackage::hasAnswersNotTakenBack()) {
            $state = HallPackage::state();
            $this->error('This computer still holds candidates\' answers'.($state ? " for {$state['exam_title']}" : '').'. Take the results back to the online site first.');
            $this->line('To throw them away and load the new exam anyway, run the command again with --force.');

            return self::FAILURE;
        }

        $key = (string) ($this->option('key') ?: getenv('HALL_KEY') ?: $this->secret('The hall key (shown on the exam\'s page online)'));

        try {
            $loaded = HallPackage::load($file, $key);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Loaded {$loaded['exam_title']} for {$loaded['organisation']}.");
        $this->line(sprintf(
            '%d candidates, %d sittings, %d questions, %d staff accounts and %d pictures.',
            $loaded['tables']['exam_registrations'] ?? 0, $loaded['tables']['exam_sessions'] ?? 0,
            $loaded['tables']['questions'] ?? 0, $loaded['tables']['users'] ?? 0, $loaded['files'],
        ));
        $this->line('Staff sign in with the same email and password as online. Start the hall with: php artisan exams:hall-server');

        return self::SUCCESS;
    }
}
