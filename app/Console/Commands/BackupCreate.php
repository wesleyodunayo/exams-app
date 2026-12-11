<?php

namespace App\Console\Commands;

use App\Support\DatabaseBackup;
use Illuminate\Console\Command;
use RuntimeException;

/** Makes an encrypted backup from the command line (the same file the nightly job and System settings give). */
class BackupCreate extends Command
{
    protected $signature = 'exams:backup
        {--path= : Where to save it (a folder or a file name; the current folder if left out)}';

    protected $description = 'Save an encrypted backup of the database, using BACKUP_PASSWORD';

    public function handle(): int
    {
        try {
            $backup = DatabaseBackup::create();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $target = (string) ($this->option('path') ?: getcwd());
        if (is_dir($target)) {
            $target = rtrim($target, '/\\').DIRECTORY_SEPARATOR.DatabaseBackup::fileName();
        }

        if (! @rename($backup['path'], $target) && ! (@copy($backup['path'], $target) && @unlink($backup['path']))) {
            @unlink($backup['path']);
            $this->error("Could not save the backup to {$target}.");

            return self::FAILURE;
        }

        $this->info("Saved {$target}");
        $this->line("{$backup['rows']} rows from {$backup['tables']} tables, ".number_format(filesize($target) / 1024, 1).' KB, encrypted.');

        return self::SUCCESS;
    }
}
