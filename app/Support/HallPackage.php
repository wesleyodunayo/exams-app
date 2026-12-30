<?php

namespace App\Support;

use App\Enums\StaffRight;
use App\Models\Exam;
use App\Models\HallTransfer;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The file that takes one exam to an exam-hall server: the exam with its sections, sittings and frozen
 * papers, the questions on those papers (with their pictures), the candidates and their seats, the
 * organisation's settings and branding, and the staff who run exam day. It is sealed with the
 * exam's hall key.
 *
 * Rows keep their ids, so the results can be matched back exactly. A link to anything not in the
 * package (the author of a question, an applicant's intake) is cleared.
 */
class HallPackage
{
    public const MAGIC = "EMSHALL1\n";

    public const FORMAT = 'examsphere-hall-exam';

    public const EXTENSION = 'examhall';

    /** Where the hall computer remembers which package it holds. */
    public const STATE_FILE = 'hall-state.json';

    /** Columns that only make sense on the site they were made on. */
    private const CLEARED_COLUMNS = [
        'users' => ['remember_token', 'active_session_token_hash', 'two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at'],
        'applicants' => ['password', 'remember_token', 'email_otp_hash', 'email_otp_sent_at', 'email_otp_expires_at', 'active_session_token_hash'],
        'exam_registrations' => ['active_session_token_hash'],
        // The hall is the exam centre: its own network is the only one there is
        'exams' => ['allowed_networks'],
        'exam_sessions' => ['allowed_networks'],
    ];

    /**
     * Switched off at the hall. Webcam photos: a hall computer serves the exam over plain http, where
     * browsers refuse the camera, and photos taken there would never come back.
     */
    private const SWITCHED_OFF_COLUMNS = [
        'exams' => ['webcam_snapshots', 'sound_clips'],
    ];

    /**
     * Why this exam cannot go to an exam hall yet; empty when it can.
     *
     * @return list<string>
     */
    public static function problemsWith(Exam $exam): array
    {
        $problems = [];

        if ($exam->isInHall()) {
            return ['It is already at an exam hall.'];
        }

        if (! in_array($exam->status, ['approved', 'scheduled'], true)) {
            $problems[] = 'The exam must be approved first.';
        }

        $sittings = $exam->sessions()->with('paper')->get();

        if ($sittings->isEmpty()) {
            $problems[] = 'It has no sittings yet.';
        } elseif ($sittings->contains(fn ($sitting) => ! $sitting->paper?->isFrozen())) {
            $problems[] = 'Every sitting needs a frozen paper.';
        }

        $registrations = DB::table('exam_registrations')->where('exam_id', $exam->id);

        $seated = (clone $registrations)->whereNotNull('exam_session_id')->where('status', '!=', 'removed')->count();

        if ($seated === 0) {
            $problems[] = 'No '.OrgType::person().' has a seat yet.';
        }

        if ((clone $registrations)->whereIn('status', ['checked_in', 'admitted', 'in_progress', 'completed'])->exists()
            || DB::table('attempts')->whereIn('exam_registration_id', (clone $registrations)->select('id'))->exists()) {
            $problems[] = ucfirst(OrgType::people()).' have already been checked in or started here.';
        }

        return $problems;
    }

    /** A file name for the download, such as hall-level-8-promotion-exam-2026-12-22.examhall */
    public static function fileName(Exam $exam): string
    {
        return 'hall-'.Str::slug(Str::limit($exam->title, 60, '')).'-'.now()->format('Y-m-d').'.'.self::EXTENSION;
    }

    /**
     * Write the package for an exam that has been sent to a hall, and return its temporary path.
     *
     * @return array{path: string, rows: int, files: int}
     */
    public static function export(HallTransfer $transfer): array
    {
        $exam = $transfer->exam;
        $ids = self::rowIds($exam);
        $tables = DatabaseBackup::parentsFirst(array_keys($ids));
        $rows = 0;
        $files = 0;

        $path = SealedFile::write(self::MAGIC, $transfer->hall_key, function (Closure $line) use ($transfer, $exam, $ids, $tables, &$rows, &$files) {
            $line([
                'type' => 'header', 'format' => self::FORMAT, 'version' => 1,
                'package_id' => $transfer->package_id,
                'exam_id' => $exam->id, 'exam_title' => $exam->title,
                'organisation' => Branding::current()->name(),
                'created_at' => now()->toIso8601String(),
                'last_migration' => DB::table('migrations')->orderByDesc('id')->value('migration'),
                'timezone' => config('app.timezone'),
                'tables' => $tables,
            ]);

            foreach ($tables as $table) {
                $line(['type' => 'table', 'name' => $table]);
                $links = self::links($table, $ids);

                foreach (self::rows($table, $ids[$table]) as $row) {
                    $line(['type' => 'row', 'data' => SealedFile::encodeRow(self::prepare($table, (array) $row, $links))]);
                    $rows++;
                }
            }

            $disk = DocumentStorage::disk();
            foreach (self::filePaths($ids) as $file) {
                if ($disk->exists($file)) {
                    $line(['type' => 'file', 'path' => $file, 'data' => base64_encode($disk->get($file))]);
                    $files++;
                }
            }

            $line(['type' => 'end', 'rows' => $rows, 'files' => $files]);
        });

        return ['path' => $path, 'rows' => $rows, 'files' => $files];
    }

    /**
     * Replace everything on this exam-hall computer with the package's exam. Only for the hall
     * computer: it empties every table first.
     *
     * @return array{exam_title: string, organisation: string, tables: array<string, int>, files: int}
     */
    public static function load(string $path, string $key): array
    {
        // The online site keeps its files in cloud storage; a hall computer keeps them on its own disk
        if (DocumentStorage::isInTheCloud()) {
            throw new RuntimeException('Load hall packages on the exam-hall computer, not on the online site.');
        }

        $existing = array_flip(DatabaseBackup::schemaTables());
        $header = null;
        $counts = [];
        $files = [];
        $ended = false;

        Schema::disableForeignKeyConstraints();

        try {
            DB::transaction(function () use ($path, $key, $existing, &$header, &$counts, &$files, &$ended) {
                if (DB::getDriverName() === 'sqlite') {
                    DB::statement('PRAGMA defer_foreign_keys = ON');
                }

                $table = null;
                $columns = [];
                $booleans = [];
                $batch = [];
                $insert = function () use (&$table, &$batch) {
                    if ($table !== null && $batch !== []) {
                        DB::table($table)->insert($batch);
                    }
                    $batch = [];
                };

                foreach (self::lines($path, $key) as $entry) {
                    $type = $entry['type'] ?? null;

                    if ($header === null) {
                        if ($type !== 'header' || ($entry['format'] ?? null) !== self::FORMAT) {
                            throw new RuntimeException('This is not an exam-hall package.');
                        }
                        $header = $entry;
                        self::refuseNewerThanThisComputer($entry['last_migration'] ?? null);

                        // Start from nothing: children before parents
                        foreach (array_reverse(DatabaseBackup::tables()) as $name) {
                            DB::table($name)->delete();
                        }

                        continue;
                    }

                    if ($type === 'row') {
                        if ($table === null) {
                            continue;
                        }

                        $row = array_intersect_key(SealedFile::decodeRow($entry['data']), $columns);
                        foreach ($booleans as $column) {
                            if (isset($row[$column])) {
                                $row[$column] = (bool) $row[$column];
                            }
                        }

                        $batch[] = $row;
                        $counts[$table]++;

                        if (count($batch) * max(1, count($row)) >= 900) {
                            $insert();
                        }

                        continue;
                    }

                    $insert();

                    if ($type === 'table') {
                        $table = isset($existing[$entry['name']]) ? (string) $entry['name'] : null;

                        if ($table !== null) {
                            $columns = array_flip(Schema::getColumnListing($table));
                            $booleans = DB::getDriverName() === 'pgsql'
                                ? collect(Schema::getColumns($table))->filter(fn (array $c) => in_array($c['type_name'], ['bool', 'boolean'], true))->pluck('name')->all()
                                : [];
                            $counts[$table] = 0;
                        }
                    } elseif ($type === 'file') {
                        $table = null;
                        $files[(string) $entry['path']] = (string) $entry['data'];
                    } elseif ($type === 'end') {
                        $ended = true;
                    } else {
                        throw new RuntimeException('The package has an entry this version does not understand. Update ExamSphere on this computer.');
                    }
                }

                if (! $ended) {
                    throw new RuntimeException('The package is incomplete, so nothing was loaded.');
                }

                if (DB::getDriverName() === 'pgsql') {
                    foreach (array_keys($counts) as $name) {
                        if (Schema::hasColumn($name, 'id')) {
                            DB::statement("select setval(pg_get_serial_sequence(?, 'id'), coalesce((select max(id) from \"{$name}\"), 1), (select max(id) from \"{$name}\") is not null)", [$name]);
                        }
                    }
                }
            });
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        $disk = DocumentStorage::disk();
        foreach ($files as $file => $data) {
            $disk->put($file, base64_decode($data));
        }

        self::rememberState([
            'package_id' => $header['package_id'],
            'exam_id' => $header['exam_id'],
            'exam_title' => $header['exam_title'],
            'organisation' => $header['organisation'],
            'timezone' => $header['timezone'] ?? null,
            'loaded_at' => now()->toIso8601String(),
            'key' => Crypt::encryptString($key),
        ]);

        return ['exam_title' => (string) $header['exam_title'], 'organisation' => (string) $header['organisation'], 'tables' => $counts, 'files' => count($files)];
    }

    /**
     * The package this hall computer holds, if any (without its key).
     *
     * @return array{package_id: string, exam_id: int, exam_title: string, organisation: string, timezone?: string|null, loaded_at: string, results_exported_at?: string}|null
     */
    public static function state(): ?array
    {
        $state = self::storedState();

        return $state === null ? null : array_diff_key($state, ['key' => true]);
    }

    /**
     * A package made by a newer ExamSphere can hold columns this computer does not have, which would be
     * dropped without a word. So it is refused until this computer is updated.
     */
    private static function refuseNewerThanThisComputer(?string $lastMigration): void
    {
        if ($lastMigration !== null && ! DB::table('migrations')->where('migration', $lastMigration)->exists()) {
            throw new RuntimeException('This package comes from a newer version of ExamSphere than the one on this computer. Update ExamSphere here, then load it again. Nothing was loaded.');
        }
    }

    /** The hall key of the package this computer holds, to seal its results with. */
    public static function hallKey(): ?string
    {
        $key = self::storedState()['key'] ?? null;

        return $key === null ? null : Crypt::decryptString($key);
    }

    /** Remember that the results as they are now have been taken away. */
    public static function markResultsExported(): void
    {
        self::rememberState([...(self::storedState() ?? []), 'results_exported_at' => now()->toIso8601String()]);
    }

    /** Whether this computer holds answers given since its results were last exported (or never exported). */
    public static function hasAnswersNotTakenBack(): bool
    {
        $exportedAt = self::storedState()['results_exported_at'] ?? null;
        $attempts = DB::table('attempts');

        return $exportedAt === null
            ? $attempts->exists()
            : $attempts->where('updated_at', '>', Carbon::parse($exportedAt))->exists();
    }

    /** @return array<string, mixed>|null */
    private static function storedState(): ?array
    {
        $file = storage_path('app/'.self::STATE_FILE);
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($state) ? $state : null;
    }

    /**
     * Each line of a package, decrypted as it is read.
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public static function lines(string $path, string $key): \Generator
    {
        return SealedFile::lines($path, self::MAGIC, HallTransfer::normaliseKey($key), [
            'not_ours' => 'This is not an exam-hall package.',
            'wrong_password' => 'Wrong hall key, or the package file is damaged.',
            'incomplete' => 'The package is incomplete, so nothing was loaded.',
            'unreadable' => 'The package file could not be opened.',
        ]);
    }

    /** @param  array<string, mixed>  $state */
    private static function rememberState(array $state): void
    {
        file_put_contents(storage_path('app/'.self::STATE_FILE), json_encode($state, JSON_PRETTY_PRINT));
    }

    /**
     * Which rows of each table go in the package: a list of ids, or null for every row.
     *
     * @return array<string, list<int|string>|null>
     */
    private static function rowIds(Exam $exam): array
    {
        $sections = DB::table('exam_sections')->where('exam_id', $exam->id)->pluck('id')->all();
        $sittings = DB::table('exam_sessions')->where('exam_id', $exam->id)->pluck('id')->all();
        $papers = DB::table('exam_papers')->whereIn('exam_session_id', $sittings)->pluck('id')->all();
        $paperQuestions = DB::table('exam_paper_questions')->whereIn('exam_paper_id', $papers);
        $questions = (clone $paperQuestions)->distinct()->pluck('question_id')->all();
        $registrations = DB::table('exam_registrations')->where('exam_id', $exam->id);

        return [
            'settings' => null,
            // The staff who come along: the ones who run exam day
            'users' => User::where('is_active', true)->get()->filter(fn (User $user) => $user->hasAnyRight(StaffRight::ManageExams, StaffRight::RunSittings))->modelKeys(),
            'exam_categories' => null,
            'topics' => null,
            'question_groups' => DB::table('questions')->whereIn('id', $questions)->whereNotNull('question_group_id')->distinct()->pluck('question_group_id')->all(),
            'questions' => $questions,
            'question_options' => DB::table('question_options')->whereIn('question_id', $questions)->pluck('id')->all(),
            'exams' => [$exam->id],
            'exam_sections' => $sections,
            'exam_section_questions' => DB::table('exam_section_questions')->whereIn('exam_section_id', $sections)->whereIn('question_id', $questions)->pluck('id')->all(),
            'section_topic_blueprints' => DB::table('section_topic_blueprints')->whereIn('exam_section_id', $sections)->pluck('id')->all(),
            'exam_sessions' => $sittings,
            'exam_papers' => $papers,
            'exam_paper_questions' => $paperQuestions->pluck('id')->all(),
            'eligible_lists' => DB::table('eligible_lists')->where('exam_id', $exam->id)->pluck('id')->all(),
            'exam_registrations' => (clone $registrations)->pluck('id')->all(),
            'staff_candidates' => (clone $registrations)->where('candidate_type', 'staff')->pluck('candidate_id')->all(),
            'applicants' => (clone $registrations)->where('candidate_type', 'applicant')->pluck('candidate_id')->all(),
        ];
    }

    /** @param  list<int|string>|null  $ids */
    private static function rows(string $table, ?array $ids): iterable
    {
        $query = DB::table($table);

        if ($ids !== null) {
            if ($ids === []) {
                return [];
            }

            $query->whereIn('id', $ids);
        }

        return Schema::hasColumn($table, 'id') ? $query->lazyById(500) : $query->orderBy(Schema::getColumnListing($table)[0])->lazy(500);
    }

    /**
     * For each column of a table that points at another table: which ids it may keep. Anything
     * else is cleared, as that row is not in the package.
     *
     * @param  array<string, list<int|string>|null>  $ids
     * @return array<string, array{keep: array<int|string, true>|null, nullable: bool, target: string}>
     */
    private static function links(string $table, array $ids): array
    {
        $nullable = collect(Schema::getColumns($table))->pluck('nullable', 'name');
        $links = [];

        foreach (Schema::getForeignKeys($table) as $key) {
            $column = $key['columns'][0];
            $target = $key['foreign_table'];
            $keep = array_key_exists($target, $ids)
                ? ($ids[$target] === null ? null : array_fill_keys($ids[$target], true))
                : [];

            $links[$column] = ['keep' => $keep, 'nullable' => (bool) ($nullable[$column] ?? false), 'target' => $target];
        }

        return $links;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, array{keep: array<int|string, true>|null, nullable: bool, target: string}>  $links
     * @return array<string, mixed>
     */
    private static function prepare(string $table, array $row, array $links): array
    {
        foreach ($links as $column => $link) {
            $value = $row[$column] ?? null;

            if ($value === null || $link['keep'] === null || isset($link['keep'][$value])) {
                continue;
            }

            if (! $link['nullable']) {
                throw new RuntimeException("The package is missing a {$link['target']} row that {$table}.{$column} needs.");
            }

            $row[$column] = null;
        }

        foreach (self::CLEARED_COLUMNS[$table] ?? [] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = null;
            }
        }

        foreach (self::SWITCHED_OFF_COLUMNS[$table] ?? [] as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = false;
            }
        }

        return $row;
    }

    /**
     * The uploaded files the hall needs: question pictures, the logo and passport photos.
     *
     * @param  array<string, list<int|string>|null>  $ids
     * @return list<string>
     */
    private static function filePaths(array $ids): array
    {
        return collect()
            ->merge(DB::table('questions')->whereIn('id', $ids['questions'])->pluck('image_path'))
            ->merge(DB::table('question_options')->whereIn('id', $ids['question_options'])->pluck('image_path'))
            ->merge(DB::table('question_groups')->whereIn('id', $ids['question_groups'])->pluck('image_path'))
            ->merge(DB::table('applicants')->whereIn('id', $ids['applicants'])->pluck('passport_path'))
            ->push(DB::table('settings')->where('key', Branding::LOGO)->value('value'))
            ->filter()->unique()->values()->all();
    }
}
