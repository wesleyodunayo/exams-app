<?php

namespace App\Support;

use App\Models\Exam;
use App\Models\HallTransfer;
use App\Models\User;
use App\Services\RankingService;
use Closure;
use Generator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The file that brings an exam's results back from an exam-hall server: what happened to each
 * candidate (check-in, admission, extra time), their attempts and answers, what was recorded during
 * the exam, the results, and the hall's logs. It is sealed with the same hall key as the package
 * that took the exam there.
 *
 * Online, the hall's attempts and results get new ids; candidates and sittings keep theirs, as they
 * came from here. A candidate added in the hall as a late addition is added here too.
 */
class HallResults
{
    public const MAGIC = "EMSRSLT1\n";

    public const FORMAT = 'examsphere-hall-results';

    public const EXTENSION = 'examresults';

    /** In the order they are written and read back: each after the tables it points to. */
    public const TABLES = ['exam_sessions', 'staff_candidates', 'applicants', 'exam_registrations', 'attempts', 'attempt_questions', 'attempt_events', 'results', 'section_results', 'registration_logs', 'audit_logs'];

    /** What exam day changes about a sitting and a candidate's place in the exam. */
    private const SITTING_COLUMNS = ['status', 'paused_at', 'paused_seconds'];

    private const REGISTRATION_COLUMNS = ['exam_session_id', 'seat_number', 'status', 'extra_time_multiplier', 'checked_in_at', 'checked_in_by', 'admitted_at', 'pin_hash', 'pin_issued_at', 'pin_expires_at', 'pin_failed_attempts', 'locked_at'];

    /** Columns that name a member of staff: the same people as online, or nobody if they are gone. */
    private const STAFF_COLUMNS = ['checked_in_by', 'recorded_by', 'user_id', 'actor_id', 'penalty_waived_by'];

    /** Only make sense on the hall computer. */
    private const DROPPED_COLUMNS = ['id', 'session_token_hash', 'active_session_token_hash'];

    public static function fileName(string $examTitle): string
    {
        return 'results-'.Str::slug(Str::limit($examTitle, 60, '')).'-'.now()->format('Y-m-d-Hi').'.'.self::EXTENSION;
    }

    /**
     * On the hall computer: write the results of the exam it holds to a temporary file.
     *
     * @return array{path: string, exam_title: string, attempts: int, results: int}
     */
    public static function export(): array
    {
        $state = HallPackage::state();
        $key = HallPackage::hallKey();

        if ($state === null || $key === null) {
            throw new RuntimeException('This computer has no exam loaded from a hall package.');
        }

        $counts = [];
        $path = SealedFile::write(self::MAGIC, $key, function (Closure $line) use ($state, &$counts) {
            $line([
                'type' => 'header', 'format' => self::FORMAT, 'version' => 1,
                'package_id' => $state['package_id'], 'exam_id' => $state['exam_id'], 'exam_title' => $state['exam_title'],
                'created_at' => now()->toIso8601String(),
            ]);

            foreach (self::TABLES as $table) {
                $line(['type' => 'table', 'name' => $table]);
                $counts[$table] = 0;

                foreach (DB::table($table)->lazyById(500) as $row) {
                    $line(['type' => 'row', 'data' => SealedFile::encodeRow((array) $row)]);
                    $counts[$table]++;
                }
            }

            $line(['type' => 'end', 'rows' => array_sum($counts)]);
        });

        HallPackage::markResultsExported();

        return ['path' => $path, 'exam_title' => (string) $state['exam_title'], 'attempts' => $counts['attempts'], 'results' => $counts['results']];
    }

    /**
     * Online: put the results from the hall in place, and unlock the exam. Everything happens in
     * one transaction: on any problem, nothing changes.
     *
     * @return array{attempts: int, results: int, added_candidates: int}
     */
    public static function import(HallTransfer $transfer, string $path, User $by): array
    {
        $exam = $transfer->exam;
        $sittings = DB::table('exam_sessions')->where('exam_id', $exam->id)->pluck('id')->flip();
        $papers = DB::table('exam_papers')->whereIn('exam_session_id', $sittings->keys())->pluck('id')->flip();
        $registrations = DB::table('exam_registrations')->where('exam_id', $exam->id)->get(['id', 'candidate_type', 'candidate_id'])->keyBy('id');

        if (DB::table('attempts')->whereIn('exam_registration_id', $registrations->keys())->exists()) {
            throw new RuntimeException(ucfirst(OrgType::people()).' of this exam have already sat it here, so results from the hall cannot be added.');
        }

        $staff = DB::table('users')->pluck('id')->flip();
        $counts = ['attempts' => 0, 'results' => 0, 'added_candidates' => 0];
        $started = [];

        DB::transaction(function () use ($transfer, $exam, $path, $sittings, $papers, $registrations, $staff, $by, &$counts, &$started) {
            $header = null;
            $table = null;
            $ended = false;
            // Hall id => id here
            $map = ['staff_candidates' => [], 'applicants' => [], 'exam_registrations' => [], 'attempts' => [], 'results' => []];
            $hallCandidates = ['staff_candidates' => [], 'applicants' => []];
            $columns = [];
            $batch = [];
            $flush = function () use (&$table, &$batch) {
                if ($batch !== []) {
                    foreach (array_chunk($batch, max(1, intdiv(900, max(1, count($batch[0]))))) as $chunk) {
                        DB::table($table)->insert($chunk);
                    }
                }
                $batch = [];
            };

            foreach (self::lines($path, $transfer->hall_key) as $entry) {
                $type = $entry['type'] ?? null;

                if ($header === null) {
                    if ($type !== 'header' || ($entry['format'] ?? null) !== self::FORMAT) {
                        throw new RuntimeException('This is not a results file from an exam hall.');
                    }
                    if (($entry['package_id'] ?? null) !== $transfer->package_id || (int) ($entry['exam_id'] ?? 0) !== $exam->id) {
                        throw new RuntimeException('These results are from a different trip to the exam hall, so they were not added.');
                    }
                    $header = $entry;

                    continue;
                }

                if ($type === 'table') {
                    $flush();
                    $table = in_array($entry['name'], self::TABLES, true) ? (string) $entry['name'] : null;
                    $columns = $table ? self::columnsOf($table) : [];

                    continue;
                }

                if ($type === 'end') {
                    $flush();
                    $ended = true;

                    continue;
                }

                if ($type !== 'row') {
                    throw new RuntimeException('The results file has an entry this version does not understand. Update ExamSphere.');
                }

                if ($table === null) {
                    continue;
                }

                $row = SealedFile::decodeRow($entry['data']);
                $hallId = $row['id'] ?? null;
                $row = self::clean($row, $columns, $staff);

                switch ($table) {
                    case 'exam_sessions':
                        if (! isset($sittings[$hallId])) {
                            throw new RuntimeException('The results name a sitting this exam does not have.');
                        }
                        DB::table('exam_sessions')->where('id', $hallId)->update(array_intersect_key($row, array_flip(self::SITTING_COLUMNS)));
                        break;

                    case 'staff_candidates':
                    case 'applicants':
                        $hallCandidates[$table][$hallId] = $row;
                        break;

                    case 'exam_registrations':
                        $type = $row['candidate_type'] ?? null;
                        $source = $type === 'applicant' ? 'applicants' : 'staff_candidates';
                        $known = $registrations[$hallId] ?? null;
                        $changes = array_intersect_key($row, array_flip(self::REGISTRATION_COLUMNS));

                        if (isset($changes['exam_session_id']) && ! isset($sittings[$changes['exam_session_id']])) {
                            throw new RuntimeException('The results name a sitting this exam does not have.');
                        }

                        if ($known && $known->candidate_type === $type && (int) $known->candidate_id === (int) $row['candidate_id']) {
                            DB::table('exam_registrations')->where('id', $hallId)->update($changes);
                            $map['exam_registrations'][$hallId] = $hallId;
                        } else {
                            // Added in the hall as a late addition
                            $candidateId = self::candidateFor($source, $hallCandidates[$source][$row['candidate_id']] ?? null);
                            $map['exam_registrations'][$hallId] = DB::table('exam_registrations')->insertGetId([
                                ...$row, 'exam_id' => $exam->id, 'candidate_id' => $candidateId,
                            ]);
                            $counts['added_candidates']++;
                        }
                        break;

                    case 'attempts':
                        $row['exam_registration_id'] = self::mapped($map['exam_registrations'], $row['exam_registration_id'] ?? null);
                        if (! isset($papers[$row['exam_paper_id'] ?? null])) {
                            throw new RuntimeException('The results name a paper this exam does not have.');
                        }
                        $map['attempts'][$hallId] = DB::table('attempts')->insertGetId($row);
                        $started[] = (int) $row['exam_registration_id'];
                        $counts['attempts']++;
                        break;

                    case 'results':
                        $row['attempt_id'] = self::mapped($map['attempts'], $row['attempt_id'] ?? null);
                        $row['exam_registration_id'] = self::mapped($map['exam_registrations'], $row['exam_registration_id'] ?? null);
                        $row['exam_id'] = $exam->id;
                        $map['results'][$hallId] = DB::table('results')->insertGetId($row);
                        $counts['results']++;
                        break;

                    case 'attempt_questions':
                    case 'attempt_events':
                        $row['attempt_id'] = self::mapped($map['attempts'], $row['attempt_id'] ?? null);
                        $batch[] = $row;
                        break;

                    case 'section_results':
                        $row['result_id'] = self::mapped($map['results'], $row['result_id'] ?? null);
                        $batch[] = $row;
                        break;

                    case 'registration_logs':
                        $row['exam_id'] = $exam->id;
                        $row['exam_registration_id'] = isset($row['exam_registration_id']) ? ($map['exam_registrations'][$row['exam_registration_id']] ?? null) : null;
                        $batch[] = $row;
                        break;

                    case 'audit_logs':
                        $row['summary'] = Str::limit('In the exam hall: '.$row['summary'], 480, '…');
                        $batch[] = $row;
                        break;
                }

                if (count($batch) >= 500) {
                    $flush();
                }
            }

            if (! $ended) {
                throw new RuntimeException('The results file is incomplete, so nothing was added.');
            }

            $transfer->update(['returned_at' => now(), 'returned_by' => $by->id]);
        });

        app(RankingService::class)->persist($exam);

        return $counts;
    }

    /**
     * Each line of a results file, decrypted as it is read.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public static function lines(string $path, string $key): Generator
    {
        return SealedFile::lines($path, self::MAGIC, HallTransfer::normaliseKey($key), [
            'not_ours' => 'This is not a results file from an exam hall.',
            'wrong_password' => 'The results file does not match this exam\'s hall key, or it is damaged.',
            'incomplete' => 'The results file is incomplete, so nothing was added.',
            'unreadable' => 'The results file could not be opened.',
        ]);
    }

    /**
     * @return array{names: array<string, true>, booleans: list<string>}
     */
    private static function columnsOf(string $table): array
    {
        $columns = Schema::getColumns($table);

        return [
            'names' => array_fill_keys(array_column($columns, 'name'), true),
            'booleans' => DB::getDriverName() === 'pgsql'
                ? array_values(array_column(array_filter($columns, fn (array $c) => in_array($c['type_name'], ['bool', 'boolean'], true)), 'name'))
                : [],
        ];
    }

    /**
     * A hall row made ready for this database: only columns it has, booleans as booleans, staff who
     * exist here, and nothing that only meant something in the hall.
     *
     * @param  array<string, mixed>  $row
     * @param  array{names: array<string, true>, booleans: list<string>}  $columns
     * @param  Collection<int, int>  $staff
     * @return array<string, mixed>
     */
    private static function clean(array $row, array $columns, $staff): array
    {
        $row = array_diff_key(array_intersect_key($row, $columns['names']), array_flip(self::DROPPED_COLUMNS));

        foreach ($columns['booleans'] as $column) {
            if (isset($row[$column])) {
                $row[$column] = (bool) $row[$column];
            }
        }

        foreach (self::STAFF_COLUMNS as $column) {
            if (isset($row[$column]) && ! isset($staff[$row[$column]])) {
                $row[$column] = null;
            }
        }

        return $row;
    }

    /** @param  array<int, int>  $map */
    private static function mapped(array $map, mixed $hallId): int
    {
        if ($hallId === null || ! isset($map[$hallId])) {
            throw new RuntimeException('The results file does not hang together, so nothing was added.');
        }

        return $map[$hallId];
    }

    /**
     * The candidate here for one added in the hall: the same person if their number is already known,
     * otherwise a new record.
     *
     * @param  array<string, mixed>|null  $row
     */
    private static function candidateFor(string $table, ?array $row): int
    {
        if ($row === null) {
            throw new RuntimeException('The results name '.OrgType::aPerson().' they do not include.');
        }

        $number = $table === 'applicants' ? 'application_number' : 'file_number';
        $existing = DB::table($table)->where($number, $row[$number] ?? null)->value('id');

        if ($existing !== null) {
            return (int) $existing;
        }

        if ($table === 'applicants') {
            throw new RuntimeException('An applicant was added in the hall who is not known here.');
        }

        return DB::table($table)->insertGetId($row);
    }
}
