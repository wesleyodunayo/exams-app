<?php

namespace App\Console\Commands;

use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamCategory;
use App\Models\ExamPaper;
use App\Models\ExamPaperQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSection;
use App\Models\ExamSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\StaffCandidate;
use App\Models\Topic;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Creates a throwaway sitting full of admitted candidates for the k6 load test (tests/Load/exam-load-test.k6.js), and removes it again.
 *
 * Everything it makes is marked: the exam is titled "LOAD TEST", the category code is LOADTEST and
 * the candidates' file numbers are LT0001, LT0002, ... All of them share one PIN.
 */
class LoadTestSetup extends Command
{
    public const TITLE = 'LOAD TEST';

    public const CATEGORY_CODE = 'LOADTEST';

    public const NUMBER_PREFIX = 'LT';

    protected $signature = 'exams:load-test
        {--candidates=100 : How many candidates to admit}
        {--questions=20 : Questions in the paper}
        {--seconds=60 : Seconds allowed for each question (with one time limit, the limit is all of them added up)}
        {--movement=per_question : per_question, whole_forward or whole_free, as on the exam form}
        {--pin= : The PIN every candidate signs in with (6 digits; random if left out)}
        {--cleanup : Remove everything an earlier run created, instead of creating it}
        {--force : Allow running when APP_ENV is production}
        {--boot : Do what the LOAD_TEST setting asks (setup or cleanup), or nothing if it is not set}';

    protected $description = 'Create (or --cleanup) a throwaway sitting of admitted candidates for the load test script';

    public function handle(): int
    {
        if ($this->option('boot')) {
            return $this->fromSettings();
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('This is a production environment. Run the load test against a copy of the site, not the live one.');
            $this->line('If this really is a copy, run again with --force.');

            return self::FAILURE;
        }

        if ($this->option('cleanup')) {
            $this->cleanup();

            return self::SUCCESS;
        }

        if (Exam::withTrashed()->where('title', self::TITLE)->exists()) {
            $this->error('A load test sitting already exists. Remove it first with --cleanup.');

            return self::FAILURE;
        }

        $candidates = max(1, (int) $this->option('candidates'));
        $questions = max(1, (int) $this->option('questions'));
        $seconds = max(10, (int) $this->option('seconds'));
        $pin = (string) ($this->option('pin') ?? str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT));
        $movement = (string) $this->option('movement');

        if (! array_key_exists($movement, Exam::MOVEMENT)) {
            $this->error('The movement must be one of: '.implode(', ', array_keys(Exam::MOVEMENT)).'.');

            return self::FAILURE;
        }

        if (! preg_match('/^\d{6}$/', $pin)) {
            $this->error('The PIN must be exactly 6 digits.');

            return self::FAILURE;
        }

        DB::transaction(fn () => $this->create($candidates, $questions, $seconds, $pin, $movement));

        $this->info("Created a load test sitting: {$candidates} candidates, {$questions} questions, ".Exam::MOVEMENT[$movement][2].'.');
        $this->line('Candidates: '.self::number(1).' to '.self::number($candidates).", all with PIN {$pin}");
        $this->newLine();
        $this->line('Now run, from your own computer (k6 from https://k6.io):');
        $this->line('  k6 run -e URL='.$this->siteAddress()." -e CANDIDATES={$candidates} -e PIN={$pin} tests/Load/exam-load-test.k6.js");
        $this->line('Remove it afterwards with: php artisan exams:load-test --cleanup');

        return self::SUCCESS;
    }

    /**
     * Run at every server start. Setting LOAD_TEST on the host is the deliberate step, so this works on
     * production; it never fails the start-up, and a restart does not create a second sitting.
     */
    private function fromSettings(): int
    {
        $action = strtolower(trim((string) config('load_test.action')));

        if ($action === '') {
            return self::SUCCESS;
        }

        if ($action === 'cleanup') {
            $this->cleanup();

            return self::SUCCESS;
        }

        if ($action !== 'setup') {
            $this->warn("LOAD_TEST must be setup or cleanup, not \"{$action}\". Nothing was done.");

            return self::SUCCESS;
        }

        if (Exam::withTrashed()->where('title', self::TITLE)->exists()) {
            $this->line('The load test sitting is already there. Nothing was done.');

            return self::SUCCESS;
        }

        $pin = (string) config('load_test.pin');

        if (! preg_match('/^\d{6}$/', $pin)) {
            $this->warn('LOAD_TEST_PIN must be exactly 6 digits. Nothing was done.');

            return self::SUCCESS;
        }

        $candidates = max(1, (int) config('load_test.candidates'));
        DB::transaction(fn () => $this->create($candidates, 20, 60, $pin));
        $this->info("Created a load test sitting: {$candidates} candidates, ".self::number(1).' to '.self::number($candidates).'.');

        return self::SUCCESS;
    }

    /** Where candidates reach this site. */
    private function siteAddress(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** LT0001, LT0002, ... */
    public static function number(int $i): string
    {
        return self::NUMBER_PREFIX.str_pad((string) $i, 4, '0', STR_PAD_LEFT);
    }

    private function create(int $candidates, int $questions, int $seconds, string $pin, string $movement = 'per_question'): void
    {
        $category = ExamCategory::create(['kind' => 'staff_cadre', 'name' => 'Load test', 'code' => self::CATEGORY_CODE]);
        $exam = Exam::create([
            'exam_category_id' => $category->id, 'title' => self::TITLE, 'cycle_year' => (int) now()->format('Y'),
            'paper_mode' => 'fixed_set', 'pass_mark' => 50, 'pass_mark_type' => 'percentage', 'status' => 'scheduled',
            'timing' => Exam::MOVEMENT[$movement][0], 'forward_only' => Exam::MOVEMENT[$movement][1],
            'duration_minutes' => Exam::MOVEMENT[$movement][0] === 'whole_exam' ? (int) ceil($questions * $seconds / 60) : null,
        ]);
        $section = ExamSection::create([
            'exam_id' => $exam->id, 'position' => 1, 'title' => 'Load test', 'question_count' => $questions,
            'seconds_per_question' => $seconds, 'marks_per_question' => 1,
        ]);
        // Long enough for everyone to finish, however the script is paced
        $sitting = ExamSession::create([
            'exam_id' => $exam->id, 'name' => self::TITLE, 'capacity' => $candidates, 'status' => 'open',
            'starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHours(6),
        ]);
        $paper = ExamPaper::create(['exam_session_id' => $sitting->id, 'generated_at' => now(), 'frozen_at' => now()]);
        $topic = Topic::create(['name' => self::TITLE, 'exam_category_id' => $category->id]);

        foreach (range(1, $questions) as $i) {
            $question = Question::create([
                'topic_id' => $topic->id, 'exam_category_id' => $category->id, 'type' => 'single_choice',
                'stem' => "Load test question {$i}", 'status' => 'approved',
            ]);
            foreach (['A', 'B', 'C', 'D'] as $position => $letter) {
                QuestionOption::create(['question_id' => $question->id, 'body' => "Option {$letter}", 'is_correct' => $position === 0, 'position' => $position + 1]);
            }
            ExamPaperQuestion::create([
                'exam_paper_id' => $paper->id, 'exam_section_id' => $section->id, 'question_id' => $question->id,
                'position' => $i, 'marks' => 1, 'seconds_allowed' => $seconds,
            ]);
        }

        // One hash for everyone: hashing hundreds of PINs one by one would be slow for nothing
        $pinHash = Hash::make($pin, ['rounds' => ExamRegistration::PIN_HASH_ROUNDS]);

        foreach (range(1, $candidates) as $i) {
            $candidate = StaffCandidate::create(['file_number' => self::number($i), 'surname' => 'Candidate', 'first_name' => 'Load '.$i]);
            ExamRegistration::create([
                'exam_id' => $exam->id, 'exam_session_id' => $sitting->id, 'candidate_type' => 'staff', 'candidate_id' => $candidate->id,
                'seat_number' => (string) $i, 'status' => 'registered', 'checked_in_at' => now(), 'admitted_at' => now(),
            ])->forceFill([
                'pin_hash' => $pinHash, 'pin_issued_at' => now(), 'pin_expires_at' => $sitting->ends_at, 'pin_failed_attempts' => 0,
            ])->save();
        }
    }

    private function cleanup(): void
    {
        $exams = Exam::withTrashed()->where('title', self::TITLE)->get();
        $category = ExamCategory::where('code', self::CATEGORY_CODE)->first();

        DB::transaction(function () use ($exams, $category) {
            foreach ($exams as $exam) {
                $registrations = ExamRegistration::where('exam_id', $exam->id)->pluck('id');
                // Attempts first (they hold on to the paper), then the papers (they hold on to the sections)
                Attempt::whereIn('exam_registration_id', $registrations)->delete();
                ExamPaper::whereIn('exam_session_id', ExamSession::where('exam_id', $exam->id)->select('id'))->delete();
                $exam->forceDelete();
            }

            if ($category) {
                Question::withTrashed()->where('exam_category_id', $category->id)->forceDelete();
                Topic::where('exam_category_id', $category->id)->delete();
                $category->delete();
            }

            StaffCandidate::withTrashed()->where('file_number', 'like', self::NUMBER_PREFIX.'%')
                ->where('surname', 'Candidate')->where('first_name', 'like', 'Load %')->forceDelete();
        });

        $this->info($exams->isEmpty() && ! $category ? 'Nothing to remove.' : 'Removed the load test sitting, its candidates and its questions.');
    }
}
