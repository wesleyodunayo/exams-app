<?php

namespace App\Services;

use App\Models\AnswerKeyCorrection;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptQuestion;
use App\Models\Exam;
use App\Models\ExamPaper;
use App\Models\ExamRegistration;
use App\Models\Question;
use App\Models\Result;
use App\Models\SectionResult;
use App\Support\Settings;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AttemptService
{
    public function __construct(private TabAwayService $tabAway) {}

    /** Seconds after a deadline in which a late save is still accepted (network lag). */
    public function activeAttempt(ExamRegistration $registration): ?Attempt
    {
        return Attempt::where('exam_registration_id', $registration->id)->where('status', 'in_progress')->latest('id')->first();
    }

    /**
     * Start the exam, or pick up where the candidate left off. Returns a submitted attempt
     * unchanged if the exam is already finished.
     *
     * @throws \DomainException
     */
    public function start(ExamRegistration $registration, Request $request): Attempt
    {
        $existing = Attempt::where('exam_registration_id', $registration->id)->latest('id')->first();
        $token = Str::random(40);

        if ($existing && $existing->status === 'in_progress') {
            $existing->update($this->clientDetails($request, $token));
            $this->event($existing, 'resumed', $request);
            $request->session()->put('attempt_token', $token);

            return $existing;
        }

        if ($existing) {
            return $existing;
        }

        $paper = $registration->examSession->paper;
        if (! $paper || ! $paper->isFrozen()) {
            throw new \DomainException('The paper for your sitting is not ready yet. Please tell the invigilator.');
        }

        $attempt = $this->createAttempt($registration, $paper, $request, $token);

        $request->session()->put('attempt_token', $token);

        return $attempt;
    }

    /** The attempt and its questions, in the order this candidate sees them. */
    private function createAttempt(ExamRegistration $registration, ExamPaper $paper, Request $request, string $token): Attempt
    {
        return DB::transaction(function () use ($registration, $paper, $request, $token) {
            $exam = $registration->exam()->with('sections')->first();
            $multiplier = (float) ($registration->extra_time_multiplier ?: 1);

            $attempt = Attempt::create([
                'exam_registration_id' => $registration->id,
                'exam_paper_id' => $paper->id,
                'attempt_no' => 1,
                'status' => 'in_progress',
                'started_at' => now(),
                // Free movement starts on the first question; the clock starts when the candidate begins
                'current_position' => $exam->allowsMovingFreely() ? 1 : 0,
            ] + $this->clientDetails($request, $token));

            $byQuestion = $paper->questions()->with('question.options')->get()->groupBy('exam_section_id');
            $position = 0;

            foreach ($exam->sections as $section) {
                $items = $byQuestion[$section->id] ?? collect();
                $items = $exam->shuffle_questions ? $items->shuffle() : $items->sortBy('position');

                foreach ($items as $paperQuestion) {
                    AttemptQuestion::create([
                        'attempt_id' => $attempt->id,
                        'exam_paper_question_id' => $paperQuestion->id,
                        'exam_section_id' => $section->id,
                        'position' => ++$position,
                        'option_order' => $this->optionOrder($paperQuestion->question, (bool) $exam->shuffle_options),
                        'seconds_allowed' => (int) round($paperQuestion->seconds_allowed * $multiplier),
                        'status' => 'pending',
                    ]);
                }
            }

            $registration->update(['status' => 'in_progress']);
            $this->event($attempt, 'started', $request);

            return $attempt;
        });
    }

    /** Only the most recent sign-in may continue the exam. */
    public function tokenMatches(Attempt $attempt, ?string $token): bool
    {
        return $token && $attempt->session_token_hash && hash_equals($attempt->session_token_hash, hash('sha256', $token));
    }

    /** Whether the invigilator has paused this candidate's sitting. While it is paused no clock runs. */
    public function isPaused(Attempt $attempt): bool
    {
        $attempt->loadMissing('registration.examSession');

        return (bool) $attempt->registration->examSession?->paused_at;
    }

    public function exam(Attempt $attempt): Exam
    {
        return $attempt->loadMissing('registration.exam')->registration->exam;
    }

    /**
     * The question the candidate is on. Closes any that ran out of time, and finishes the exam when none are left,
     * or, with one time limit for the whole exam, when that has run out.
     */
    public function current(Attempt $attempt): ?AttemptQuestion
    {
        $exam = $this->exam($attempt);

        // While the sitting is paused nothing runs out: the deadlines are moved when it resumes
        if (! $this->isPaused($attempt)) {
            if ($exam->isWholeExamTimed() && $this->examTimeIsUp($attempt)) {
                $this->finish($attempt, 'time_expired');

                return null;
            }

            $this->closeExpired($attempt);
        }

        // Moving freely: whichever question the candidate went to. Nothing closes until they finish.
        if ($exam->allowsMovingFreely()) {
            return $attempt->questions()->where('position', max(1, $attempt->current_position))->first()
                ?? $attempt->questions()->first();
        }

        $next = $attempt->questions()->where('status', 'pending')->first();

        if (! $next) {
            $this->finish($attempt, 'completed');

            return null;
        }

        return $next;
    }

    private function closeExpired(Attempt $attempt): void
    {
        $attempt->questions()
            ->where('status', 'pending')->whereNotNull('deadline_at')->where('deadline_at', '<=', now())
            ->get()
            ->each(fn ($aq) => $this->close($aq, 'timeout'));
    }

    // ---- One time limit for the whole exam ----

    /** Start the exam's clock, once. The extra-time allowance stretches it. */
    public function startClock(Attempt $attempt): void
    {
        if ($attempt->deadline_at) {
            return;
        }

        $multiplier = (float) ($attempt->registration->extra_time_multiplier ?: 1);
        $attempt->update(['deadline_at' => now()->addSeconds((int) round($this->exam($attempt)->totalSeconds() * $multiplier))]);
    }

    public function examRemainingMs(Attempt $attempt): int
    {
        if (! $attempt->deadline_at) {
            $multiplier = (float) ($attempt->registration->extra_time_multiplier ?: 1);

            return (int) round($this->exam($attempt)->totalSeconds() * $multiplier) * 1000;
        }

        return max(0, (int) ($attempt->deadline_at->getPreciseTimestamp(3) - now()->getPreciseTimestamp(3)));
    }

    /** Past the deadline, and past the allowance for a slow connection too, so a last answer on its way still counts. */
    public function examTimeIsUp(Attempt $attempt): bool
    {
        return $attempt->deadline_at !== null
            && now()->gt($attempt->deadline_at->copy()->addSeconds(Settings::int('exam.timer_grace_seconds')));
    }

    /** Moving freely: go to another question. */
    public function moveTo(Attempt $attempt, int $position): void
    {
        $position = max(1, min($position, $attempt->questions()->count()));
        $attempt->update(['current_position' => $position]);
    }

    /** Start the clock on a question. */
    public function serve(AttemptQuestion $aq): void
    {
        $aq->update(['served_at' => now(), 'deadline_at' => now()->addSeconds($aq->seconds_allowed)]);
    }

    public function remainingMs(AttemptQuestion $aq): int
    {
        if (! $aq->deadline_at) {
            return $aq->seconds_allowed * 1000;
        }

        return max(0, (int) ($aq->deadline_at->getPreciseTimestamp(3) - now()->getPreciseTimestamp(3)));
    }

    public function isOpenForAnswer(AttemptQuestion $aq): bool
    {
        $attempt = $aq->attempt;

        if ($this->exam($attempt)->isWholeExamTimed()) {
            return $aq->status === 'pending' && $attempt->status === 'in_progress' && $attempt->deadline_at !== null && ! $this->examTimeIsUp($attempt);
        }

        return $aq->status === 'pending'
            && $aq->deadline_at
            && now()->lte($aq->deadline_at->copy()->addSeconds(Settings::int('exam.timer_grace_seconds')));
    }

    /** Lock a question, score it, and move on. */
    public function close(AttemptQuestion $aq, string $reason): void
    {
        if ($aq->status !== 'pending') {
            return;
        }

        $aq->loadMissing('paperQuestion', 'attempt.registration.exam');
        $exam = $aq->attempt->registration->exam;
        [$isCorrect, $marks] = $this->score($aq, $exam);

        $aq->update([
            'status' => $reason === 'timeout' ? 'timed_out' : (($aq->selected_option_ids ?? []) ? 'answered' : 'unanswered'),
            'is_correct' => $isCorrect,
            'marks_awarded' => $marks,
        ]);

        // Only a question's own timer is worth an event; the whole exam's running out is recorded once, on submission
        if ($reason === 'timeout' && $aq->deadline_at !== null) {
            $this->event($aq->attempt, 'question_timed_out', null, ['position' => $aq->position]);
        }
    }

    public function finish(Attempt $attempt, string $reason): void
    {
        if ($attempt->status !== 'in_progress') {
            return;
        }

        DB::transaction(function () use ($attempt, $reason) {
            // With one time limit, what was still open when it ran out is closed as timed out, so time given
            // back afterwards knows what to reopen. Saved answers count either way.
            $closeAs = $reason === 'time_expired' && $this->exam($attempt)->isWholeExamTimed() ? 'timeout' : 'manual';

            foreach ($attempt->questions()->where('status', 'pending')->get() as $aq) {
                $aq->setRelation('attempt', $attempt);
                $this->close($aq, $closeAs);
            }

            $attempt->update(['status' => 'submitted', 'submitted_at' => now(), 'submit_reason' => $reason]);
            $attempt->registration->update(['status' => 'completed']);

            $this->computeResult($attempt);
            $this->event($attempt, 'submitted', null, ['reason' => $reason]);
        });
    }

    /**
     * The latest moment an attempt could still honestly be running: the sitting's end, plus the whole
     * exam's time (stretched by any extra-time allowance), plus ten minutes. After that it was abandoned,
     * for example a computer that died and a candidate who never came back.
     */
    public function abandonAfter(Attempt $attempt): CarbonInterface
    {
        $registration = $attempt->registration;
        $multiplier = (float) ($registration->extra_time_multiplier ?: 1);

        return $registration->examSession->ends_at->copy()
            ->addSeconds((int) round($registration->exam->totalSeconds() * $multiplier) + 600);
    }

    /**
     * Unfinished attempts, optionally for one exam or sitting, with when each may be submitted.
     * A paused sitting's attempts are never abandoned: their clocks are stopped.
     *
     * @return Collection<int, array{attempt: Attempt, after: CarbonInterface, abandoned: bool}>
     */
    public function unfinished(?int $examId = null, ?int $sittingId = null): Collection
    {
        return Attempt::where('status', 'in_progress')
            ->whereHas('registration', fn ($q) => $q
                ->when($examId, fn ($q) => $q->where('exam_id', $examId))
                ->when($sittingId, fn ($q) => $q->where('exam_session_id', $sittingId)))
            ->with('registration.exam.sections', 'registration.examSession')
            ->get()
            ->filter(fn (Attempt $a) => $a->registration?->examSession !== null)
            ->map(function (Attempt $attempt) {
                $after = $this->abandonAfter($attempt);

                return [
                    'attempt' => $attempt,
                    'after' => $after,
                    'abandoned' => ! $attempt->registration->examSession->isPaused() && now()->gt($after),
                ];
            })
            ->values();
    }

    /** Submit every abandoned attempt (optionally for one exam or sitting) as it stands. Returns how many. */
    public function finishAbandoned(?int $examId = null, ?int $sittingId = null): int
    {
        $abandoned = $this->unfinished($examId, $sittingId)->where('abandoned', true);

        foreach ($abandoned as $row) {
            $this->finish($row['attempt'], 'time_expired');
        }

        return $abandoned->count();
    }

    public function event(Attempt $attempt, string $type, ?Request $request = null, ?array $meta = null): void
    {
        AttemptEvent::create([
            'attempt_id' => $attempt->id,
            'event_type' => $type,
            'meta' => $meta,
            'ip_address' => $request?->ip(),
            'created_at' => now(), // the app's clock, the same one absences are measured with
        ]);
    }

    // ---- Scoring ----

    /**
     * Single choice and true/false: the one correct option. Multi-select: all-or-nothing, so the selection
     * must match the correct options exactly. A wrong answer costs the exam's negative-marking fraction of the mark.
     *
     * @return array{0: ?bool, 1: float}
     */
    private function score(AttemptQuestion $aq, $exam): array
    {
        $selected = collect($aq->selected_option_ids ?? [])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        if (! $selected) {
            return [null, 0.0];
        }

        // The key in force for this exam: a correction made after an appeal, otherwise the bank
        $correct = AnswerKeyCorrection::correctOptionIds((int) $exam->id, (int) $aq->paperQuestion->question_id);

        $isCorrect = $selected === $correct;
        $mark = (float) $aq->paperQuestion->marks;
        $marks = $isCorrect ? $mark : -((float) $exam->negative_mark_fraction * $mark);

        return [$isCorrect, round($marks, 2)];
    }

    /**
     * Mark a finished attempt again from the answers already saved, and rebuild its result.
     * It never changes what the candidate chose. It is used after an appeal or a corrected answer key.
     * Ranks are not touched here; the caller persists them when results are released.
     */
    public function rescore(Attempt $attempt): ?Result
    {
        return DB::transaction(function () use ($attempt) {
            $attempt->loadMissing('registration.exam');
            $exam = $attempt->registration->exam;

            $attempt->questions()->with('paperQuestion')->where('status', '!=', 'pending')->get()
                ->each(function (AttemptQuestion $aq) use ($exam) {
                    [$isCorrect, $marks] = $this->score($aq, $exam);
                    $aq->update(['is_correct' => $isCorrect, 'marks_awarded' => $marks]);
                });

            $this->computeResult($attempt);

            return Result::where('attempt_id', $attempt->id)->first();
        });
    }

    /** The figures an appeal compares before and after. @return array{total: float, max: float, percentage: float, passed: bool}|null */
    public static function snapshot(?Result $result): ?array
    {
        return $result ? [
            'total' => (float) $result->total_marks,
            'max' => (float) $result->max_marks,
            'percentage' => (float) $result->percentage,
            'passed' => (bool) $result->passed,
        ] : null;
    }

    private function computeResult(Attempt $attempt): void
    {
        $registration = $attempt->registration;
        $exam = $registration->exam()->with('sections')->first();
        $bySection = $attempt->questions()->with('paperQuestion')->get()->groupBy('exam_section_id');

        $total = 0.0;
        $max = 0.0;
        $sections = [];

        foreach ($exam->sections as $section) {
            $rows = $bySection[$section->id] ?? collect();
            $marks = round($rows->sum(fn ($r) => (float) $r->marks_awarded), 2);
            $sectionMax = round($rows->sum(fn ($r) => (float) $r->paperQuestion->marks), 2);

            $sections[] = [
                'exam_section_id' => $section->id,
                'marks' => $marks,
                'max_marks' => $sectionMax,
                'correct_count' => $rows->filter(fn ($r) => $r->is_correct === true)->count(),
                'wrong_count' => $rows->filter(fn ($r) => $r->is_correct === false)->count(),
                'unanswered_count' => $rows->filter(fn ($r) => $r->is_correct === null)->count(),
            ];

            $total += $marks;
            $max += $sectionMax;
        }

        $raw = max(0.0, round($total, 2));

        // The tab-away rule is fixed the first time a result is worked out (at submission), so a
        // later change to the settings never changes an earlier penalty. Recalculating keeps it.
        $existing = Result::where('attempt_id', $attempt->id)->first();
        $rule = $existing ? $existing->penalty_rule : TabAwayService::currentRule();
        ['marks' => $penalty, 'absences' => $absences] = $this->tabAway->penaltyFor($attempt, $rule);

        // Marks staff took off by hand stay off however often the result is worked out again
        $deducted = $existing ? (float) $existing->deductions()->inForce()->sum('marks') : 0.0;

        $total = max(0.0, round($raw - ($existing?->penalty_waived ? 0.0 : $penalty) - $deducted, 2));
        $percentage = $max > 0 ? round($total / $max * 100, 2) : 0.0;
        $passMark = (float) $exam->pass_mark;
        $passed = $exam->pass_mark_type === 'percentage' ? $percentage >= $passMark : $total >= $passMark;

        $result = Result::updateOrCreate(
            ['attempt_id' => $attempt->id],
            [
                'exam_registration_id' => $registration->id,
                'exam_id' => $exam->id,
                'raw_marks' => $raw,
                'penalty_marks' => $penalty,
                'penalty_absences' => $absences,
                'penalty_rule' => $rule,
                'total_marks' => $total,
                'max_marks' => round($max, 2),
                'percentage' => $percentage,
                'passed' => $passed,
            ]
        );

        SectionResult::where('result_id', $result->id)->delete();
        foreach ($sections as $row) {
            SectionResult::create($row + ['result_id' => $result->id]);
        }
    }

    // ---- Helpers ----

    /** The option ids in the order this candidate sees them. "All/None of the above" stay last; true/false stays fixed. */
    private function optionOrder(Question $question, bool $shuffle): array
    {
        $options = $question->options->sortBy('position')->values();

        if (! $shuffle || $question->type === 'true_false') {
            return $options->pluck('id')->all();
        }

        $free = $options->reject(fn ($o) => $o->pin_last)->shuffle()->pluck('id');
        $pinned = $options->filter(fn ($o) => $o->pin_last)->pluck('id');

        return $free->merge($pinned)->values()->all();
    }

    private function clientDetails(Request $request, string $token): array
    {
        return [
            'session_token_hash' => hash('sha256', $token),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, ''),
            'last_seen_at' => now(),
        ];
    }
}
