<?php

namespace App\Console\Commands;

use App\Support\DatabaseBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Puts the data from an encrypted backup (made by the nightly job or the "Download a backup"
 * button) back into this database. Run the migrations first, so the tables exist.
 *
 * To look inside a backup safely, restore it on your own computer: point .env at a fresh
 * SQLite file, run "php artisan migrate", then this command.
 */
class BackupRestore extends Command
{
    protected $signature = 'exams:restore
        {file : The .esbackup file}
        {--password= : The BACKUP_PASSWORD it was made with (asked for if left out)}
        {--force : Do not ask for confirmation, and allow running when APP_ENV is production}';

    protected $description = 'Replace this database\'s data with the data in an encrypted backup';

    public function handle(): int
    {
        $file = (string) $this->argument('file');

        if (! is_file($file)) {
            $this->error("There is no file at {$file}.");

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('This is a production environment, and restoring replaces all its data.');
            $this->line('If that is really what you want, run again with --force.');

            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?? $this->secret('Backup password'));
        $database = DB::connection()->getDatabaseName();

        if (! $this->option('force') && ! $this->confirm("This replaces all the data in {$database} with the backup's. Continue?")) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $result = DatabaseBackup::restore($file, $password);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        $this->info('Restored the backup made '.$result['created_at'].': '.array_sum($result['tables']).' rows in '.count($result['tables']).' tables.');

        if ($result['skipped_tables'] !== []) {
            $this->warn('Not in this database, so left out: '.implode(', ', $result['skipped_tables']).'. Run the migrations and restore again.');
        }

        if ($result['dropped_columns'] !== []) {
            $this->warn('Columns this database no longer has, so left out: '.implode(', ', $result['dropped_columns']).'.');
        }

        $here = DB::table('migrations')->orderByDesc('id')->value('migration');
        if ($result['last_migration'] && $here !== $result['last_migration']) {
            $this->warn("The backup came from a database at migration {$result['last_migration']}; this one is at {$here}. Check the data looks right.");
        }

        return self::SUCCESS;
    }
}
