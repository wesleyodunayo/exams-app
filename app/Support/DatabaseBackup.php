<?php

namespace App\Support;

use Closure;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * A copy of every table that holds real data (results, registrations, applicants, questions, staff),
 * compressed and encrypted with a password only the office holds, so the file can sit anywhere,
 * even somewhere public, without exposing anything.
 *
 * The file is gzipped JSON lines, cut into 1 MB pieces that are each sealed with AES-256-GCM.
 * The key comes from the password (PBKDF2-SHA256). The last piece is marked, so a file that
 * was cut short is refused rather than half restored. It works the same on SQLite, MySQL and
 * Postgres, so a backup from the exam-hall server (SQLite) can be restored online (Postgres).
 */
class DatabaseBackup
{
    // Kept from ExamSphere, so its backups can be restored here
    public const FORMAT = 'examsphere-backup';

    private const MAGIC = "ESBACKUP1\n";

    /** Rebuilt by the app itself, or only short-lived: copying them would restore nothing useful. */
    private const SKIPPED_TABLES = ['migrations', 'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'password_reset_tokens', 'prep_password_reset_tokens'];

    public const MIN_PASSWORD_LENGTH = 12;

    /** Whether a long enough password is set, so a backup can be made. */
    public static function isConfigured(): bool
    {
        return mb_strlen((string) config('backup.password')) >= self::MIN_PASSWORD_LENGTH;
    }

    public static function fileName(): string
    {
        return 'examsphere-backup-'.now()->format('Y-m-d-His').'.esbackup';
    }

    /**
     * The tables to copy, each after the tables it refers to. Postgres checks foreign keys row by row
     * and cannot switch that off for an ordinary user, so a restore must insert parents first.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $tables = collect(self::schemaTables())
            ->reject(fn (string $t) => in_array($t, self::SKIPPED_TABLES, true) || str_starts_with($t, 'sqlite_'))
            ->sort()->values()->all();

        return self::parentsFirst($tables);
    }

    /**
     * Every table in the schema in use.
     *
     * @return list<string>
     */
    public static function schemaTables(): array
    {
        $schema = DB::getDriverName() === 'pgsql' ? DB::selectOne('select current_schema() as name')->name : null;

        return Schema::getTableListing($schema, schemaQualified: false);
    }

    /**
     * Order tables so each comes after every table its foreign keys point to. A table that refers to
     * itself (a question's earlier version) is fine: rows are copied in id order, older rows first.
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    public static function parentsFirst(array $tables): array
    {
        $parents = [];
        foreach ($tables as $table) {
            $parents[$table] = collect(Schema::getForeignKeys($table))->pluck('foreign_table')
                ->filter(fn (string $parent) => $parent !== $table && in_array($parent, $tables, true))
                ->unique()->values()->all();
        }

        $ordered = [];
        while (count($ordered) < count($tables)) {
            $ready = array_values(array_filter($tables, fn (string $t) => ! in_array($t, $ordered, true) && array_diff($parents[$t], $ordered) === []));

            // A loop between tables cannot be ordered: keep the rest as they are rather than stop
            $ordered = array_merge($ordered, $ready ?: array_values(array_diff($tables, $ordered)));
        }

        return $ordered;
    }

    /**
     * Write an encrypted backup to a new temporary file and return its path.
     *
     * @return array{path: string, tables: int, rows: int}
     */
    public static function create(?string $password = null): array
    {
        $password ??= (string) config('backup.password');

        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException('Set BACKUP_PASSWORD (at least '.self::MIN_PASSWORD_LENGTH.' characters) before making a backup.');
        }

        $tables = self::tables();
        $rows = 0;

        $path = SealedFile::write(self::MAGIC, $password, function (Closure $line) use ($tables, &$rows) {
            $line([
                'type' => 'header', 'format' => self::FORMAT, 'version' => 1,
                'created_at' => now()->toIso8601String(), 'driver' => DB::getDriverName(),
                'last_migration' => self::lastMigration(), 'tables' => $tables,
            ]);

            foreach ($tables as $table) {
                $line(['type' => 'table', 'name' => $table]);

                foreach (self::rowsOf($table) as $row) {
                    $line(['type' => 'row', 'data' => SealedFile::encodeRow((array) $row)]);
                    $rows++;
                }
            }

            $line(['type' => 'end', 'rows' => $rows]);
        });

        return ['path' => $path, 'tables' => count($tables), 'rows' => $rows];
    }

    /**
     * Replace the data in this database with the backup's. The tables must already exist
     * (run the migrations first). Everything happens in one transaction: on any problem,
     * nothing changes.
     *
     * @return array{created_at: string, tables: array<string, int>, skipped_tables: list<string>, dropped_columns: list<string>, last_migration: ?string}
     */
    public static function restore(string $path, string $password): array
    {
        $existing = array_flip(self::schemaTables());
        $columns = [];
        $booleans = [];
        $counts = [];
        $skipped = [];
        $dropped = [];
        $header = null;
        $ended = false;

        Schema::disableForeignKeyConstraints();

        try {
            DB::transaction(function () use ($path, $password, $existing, &$columns, &$booleans, &$counts, &$skipped, &$dropped, &$header, &$ended) {
                // SQLite ignores the switch above inside a transaction; deferring checks to the commit works there
                if (DB::getDriverName() === 'sqlite') {
                    DB::statement('PRAGMA defer_foreign_keys = ON');
                }

                $table = null;
                $batch = [];

                foreach (self::lines($path, $password) as $entry) {
                    $type = $entry['type'] ?? null;

                    if ($header === null) {
                        if ($type !== 'header' || ($entry['format'] ?? null) !== self::FORMAT) {
                            throw new RuntimeException('This is not a backup of this app.');
                        }
                        $header = $entry;

                        // Empty every table first: emptying one later could cascade into rows already restored.
                        // Children before parents, so Postgres never sees a row lose what it points to.
                        $toEmpty = array_values(array_filter($header['tables'] ?? [], fn (string $name) => isset($existing[$name])));
                        foreach (array_reverse(self::parentsFirst($toEmpty)) as $name) {
                            DB::table($name)->delete();
                        }

                        continue;
                    }

                    if ($type === 'row') {
                        if ($table === null) {
                            continue;
                        }

                        $row = SealedFile::decodeRow($entry['data']);
                        foreach (array_keys(array_diff_key($row, $columns[$table])) as $column) {
                            $dropped[] = $table.'.'.$column;
                            unset($row[$column]);
                        }

                        // SQLite and MySQL keep true/false as 1/0; Postgres refuses a number for a boolean
                        foreach ($booleans[$table] as $column) {
                            if (isset($row[$column])) {
                                $row[$column] = (bool) $row[$column];
                            }
                        }

                        $batch[] = $row;
                        $counts[$table]++;

                        // Keep each insert under SQLite's limit on bound values
                        if (count($batch) * max(1, count($row)) >= 900) {
                            DB::table($table)->insert($batch);
                            $batch = [];
                        }

                        continue;
                    }

                    if ($table !== null && $batch !== []) {
                        DB::table($table)->insert($batch);
                    }
                    $batch = [];

                    if ($type === 'table') {
                        $table = (string) $entry['name'];

                        if (! isset($existing[$table])) {
                            $skipped[] = $table;
                            $table = null;

                            continue;
                        }

                        $columns[$table] = array_flip(Schema::getColumnListing($table));
                        $booleans[$table] = DB::getDriverName() === 'pgsql'
                            ? collect(Schema::getColumns($table))->filter(fn (array $c) => in_array($c['type_name'], ['bool', 'boolean'], true))->pluck('name')->all()
                            : [];
                        $counts[$table] = 0;
                    } elseif ($type === 'end') {
                        $ended = true;
                    } else {
                        throw new RuntimeException('The backup has an entry this version does not understand.');
                    }
                }

                if (! $ended) {
                    throw new RuntimeException('The backup is incomplete, so nothing was restored.');
                }

                // Postgres does not move its id counters past rows inserted with their own ids
                if (DB::getDriverName() === 'pgsql') {
                    foreach (array_keys($counts) as $name) {
                        if (isset($columns[$name]['id'])) {
                            DB::statement("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from \"{$name}\"), 1), (select max(id) from \"{$name}\") is not null)", [$name]);
                        }
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        return [
            'created_at' => (string) $header['created_at'],
            'tables' => $counts,
            'skipped_tables' => $skipped,
            'dropped_columns' => array_values(array_unique($dropped)),
            'last_migration' => $header['last_migration'] ?? null,
        ];
    }

    /**
     * Each entry in the backup, decrypted and decompressed as it is read.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function lines(string $path, string $password): Generator
    {
        return SealedFile::lines($path, self::MAGIC, $password, [
            'not_ours' => 'This is not a backup of this app.',
            'wrong_password' => 'Wrong password, or the backup file is damaged.',
            'incomplete' => 'The backup is incomplete, so nothing was restored.',
            'unreadable' => 'The backup file could not be opened.',
        ]);
    }

    /** Read in pages, so a large table never has to fit in memory at once. */
    private static function rowsOf(string $table): iterable
    {
        $columns = Schema::getColumnListing($table);
        $query = DB::table($table);

        return in_array('id', $columns, true)
            ? $query->lazyById(500)
            : $query->orderBy($columns[0])->lazy(500);
    }

    private static function lastMigration(): ?string
    {
        return Schema::hasTable('migrations') ? DB::table('migrations')->orderByDesc('id')->value('migration') : null;
    }
}
