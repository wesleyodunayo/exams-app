<?php

namespace App\Services;

use App\Enums\StaffRight;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\AttemptQuestion;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\RegistrationLog;
use App\Models\Result;
use App\Models\User;
use App\Support\OrgType;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Giving time back after something went wrong (a power cut, a network fault), and pausing a whole sitting.
 *
 * The exam keeps a server deadline for each question. When a candidate's connection drops, that deadline passes
 * and the question is closed as timed out the next time their page loads. So what is lost is the question they
 * were on. A grant puts it back with a fresh timer, keeping any answer already saved. It never gives more than one
 * full question timer, and every grant needs a reason and is logged.
 */
class TimeGrantService
{
    /**
     * A question closed more than this many seconds after its deadline was probably closed late because the
     * candidate's connection was down. An ordinary timeout closes within a second or two, when the page reloads.
     */
    public const OUTAGE_GAP_SECONDS = 20;

    /** The most time given back at once with one time limit for the whole exam. */
    public const WHOLE_EXAM_CAP_SECONDS = 3600;

    public function __construct(private AttemptService $attempts) {}

    // ---- One candidate -------------------------------------------------------------------------------------------

    /**
     * What a grant would do for this attempt right now.
     *
     * @return array{mode: ?string, question: ?AttemptQuestion, why: ?string, gap: int, likely: bool}
     *                                                                                                gap: how many seconds after its deadline the question was closed (or has been waiting to be closed).
     *                                                                                                likely: whether that gap looks like a lost connection rather than an ordinary timeout.
     *                                                                                                mode: extend (a question is open or has run out but is not yet closed), reopen (the last question was
     *                                                                                                closed as timed out), reopen_submitted (the exam ended on a timed-out last question and results are not out),
     *                                                                                                or null with the reason in why.
     */
    public function plan(Attempt $attempt): array
    {
        $attempt->loadMissing('registration.exam', 'registration.examSession');

        if ($attempt->registration->exam->isWholeExamTimed()) {
            return $this->planWholeExam($attempt);
        }

        if ($attempt->status === 'submitted') {
            $last = $attempt->questions()->orderByDesc('position')->first();

            if ($attempt->registration->exam->results_released_at) {
                return $this->none('The results have been released. Time can no longer be given back here. If it is a fair complaint, the '.OrgType::person().' can ask for a remark.');
            }
            if ($attempt->submit_reason === 'completed' && $last && $last->status === 'timed_out') {
                return $this->found('reopen_submitted', $last, $this->closedLate($last));
            }

            return $this->none('This '.OrgType::person().' has already finished and no question was lost to the timer.');
        }

        if ($attempt->status !== 'in_progress') {
            return $this->none('This attempt is not in progress.');
        }

        $pending = $attempt->questions()->where('status', 'pending')->orderBy('position')->first();

        // A question that has run out but has not been closed yet (the candidate has not reconnected)
        if ($pending && $pending->served_at && $pending->deadline_at && $pending->deadline_at->lte(now())) {
            return $this->found('extend', $pending, max(0, now()->getTimestamp() - $pending->deadline_at->getTimestamp()));
        }

        // The usual case: the candidate reconnected, the question they were on was closed as timed out, and the next one has started
        $last = $attempt->questions()->where('status', '!=', 'pending')->orderByDesc('position')->first();
        if ($last && $last->status === 'timed_out') {
            if ($pending && ! empty($pending->selected_option_ids)) {
                return $this->none('The '.OrgType::person().' has already moved on and answered the next question, so the lost one cannot be put back.');
            }

            return $this->found('reopen', $last, $this->closedLate($last));
        }

        // A question that is still running: it can be given a fresh start, never a shorter one
        if ($pending && $pending->served_at) {
            return $this->found('extend', $pending, 0);
        }

        return $this->none('No question has been lost to the timer, so there is nothing to give back.');
    }

    /** How many times an invigilator has given this candidate time back. Bulk grants do not count. */
    public function used(Attempt $attempt): int
    {
        return AttemptEvent::where('attempt_id', $attempt->id)->where('event_type', 'time_granted')->count();
    }

    /** Invigilators are limited; those who set up exams are not. */
    public function isLimited(User $by): bool
    {
        return ! $by->hasRight(StaffRight::ManageExams);
    }

    /**
     * @return array{mode: string, position: int, seconds: int, gap: int, outage_likely: bool}
     *
     * @throws \DomainException
     */
    public function grant(Attempt $attempt, User $by, int $seconds, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException('Say what happened. A reason of at least 5 characters is needed.');
        }

        $this->requireOpenSitting($attempt);

        if ($this->isLimited($by) && $this->used($attempt) >= Settings::int('exam.max_time_grants')) {
            throw new \DomainException('This '.OrgType::person().' has already been given time back '.Settings::int('exam.max_time_grants').' times. Ask an exam officer to decide.');
        }

        $done = DB::transaction(fn () => $this->apply($attempt, $seconds));

        $this->record($attempt, $by, 'time_granted', $done, $reason);

        $label = $attempt->registration->candidate?->file_number ?? $attempt->registration->candidate?->application_number ?? '#'.$attempt->exam_registration_id;
        $where = in_array($done['mode'], ['extend_exam', 'reopen_exam'], true) ? 'whole exam' : "question {$done['position']}";
        RegistrationLog::record($attempt->registration->exam_id, 'time_granted', "{$label} · {$where} · {$done['seconds']}s", $reason, $attempt->exam_registration_id);

        return $done;
    }

    // ---- Everyone in a sitting -----------------------------------------------------------------------------------

    /**
     * After an outage nobody paused: give every affected candidate the same time back. Candidates with nothing to
     * give back are skipped. This does not use up anyone's individual limit.
     *
     * @return array{given: int, skipped: int}
     *
     * @throws \DomainException
     */
    public function grantAll(ExamSession $sitting, User $by, int $seconds, string $reason): array
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException('Say what happened. A reason of at least 5 characters is needed.');
        }
        if ($sitting->status === 'closed') {
            throw new \DomainException('This sitting is closed.');
        }
        if ($sitting->isPaused()) {
            throw new \DomainException('Resume the sitting first.');
        }

        $given = 0;
        $skipped = 0;

        $attempts = Attempt::whereHas('registration', fn ($q) => $q->where('exam_session_id', $sitting->id))
            ->whereIn('status', ['in_progress', 'submitted'])->with('registration.exam')->get();

        foreach ($attempts as $attempt) {
            $plan = $this->plan($attempt);

            // Only people who were probably cut off. Ordinary timeouts and questions still running are left alone.
            if ($plan['mode'] === null || ! $plan['likely']) {
                $skipped++;

                continue;
            }

            $done = DB::transaction(fn () => $this->apply($attempt, $seconds));
            $this->record($attempt, $by, 'time_granted_bulk', $done, $reason);
            $given++;
        }

        RegistrationLog::record($sitting->exam_id, 'time_given_all', "{$sitting->name} · {$given} candidate(s) · {$seconds}s", $reason);

        return ['given' => $given, 'skipped' => $skipped];
    }

    // ---- Pause the whole sitting ---------------------------------------------------------------------------------

    /** Freeze everyone's clock. Candidates see a waiting screen until the sitting is resumed. */
    public function pause(ExamSession $sitting, User $by, string $reason): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw new \DomainException('Say why the sitting is being paused. A reason of at least 5 characters is needed.');
        }
        if ($sitting->status === 'closed') {
            throw new \DomainException('This sitting is closed.');
        }
        if ($sitting->isPaused()) {
            throw new \DomainException('This sitting is already paused.');
        }

        DB::transaction(function () use ($sitting, $by, $reason) {
            $sitting->update(['paused_at' => now()]);

            foreach ($this->inProgress($sitting) as $attempt) {
                $this->event($attempt, $by, 'sitting_paused', ['reason' => $reason]);
            }
        });

        RegistrationLog::record($sitting->exam_id, 'sitting_paused', $sitting->name, $reason);
    }

    /**
     * Start the clocks again. Every question that was still running gets back exactly the time it had when the
     * sitting was paused, and the sitting's end and the candidates' PINs are pushed back by the same amount.
     * A question that had already run out before the pause stays run out.
     *
     * @return int seconds the sitting was paused
     */
    public function resume(ExamSession $sitting, User $by): int
    {
        if (! $sitting->isPaused()) {
            throw new \DomainException('This sitting is not paused.');
        }

        $pausedAt = $sitting->paused_at;
        $seconds = max(0, now()->getTimestamp() - $pausedAt->getTimestamp());

        DB::transaction(function () use ($sitting, $by, $pausedAt, $seconds) {
            foreach ($this->inProgress($sitting) as $attempt) {
                $attempt->questions()->where('status', 'pending')->whereNotNull('deadline_at')->where('deadline_at', '>', $pausedAt)->get()
                    ->each(fn (AttemptQuestion $aq) => $aq->update(['deadline_at' => $aq->deadline_at->copy()->addSeconds($seconds)]));

                // One time limit for the whole exam: its deadline moves the same way
                if ($attempt->deadline_at && $attempt->deadline_at->gt($pausedAt)) {
                    $attempt->update(['deadline_at' => $attempt->deadline_at->copy()->addSeconds($seconds)]);
                }

                $this->event($attempt, $by, 'sitting_resumed', ['paused_seconds' => $seconds]);
            }

            ExamRegistration::where('exam_session_id', $sitting->id)->whereNotNull('pin_expires_at')->get()
                ->each(fn (ExamRegistration $r) => $r->update(['pin_expires_at' => $r->pin_expires_at->copy()->addSeconds($seconds)]));

            $sitting->update([
                'paused_at' => null,
                'paused_seconds' => $sitting->paused_seconds + $seconds,
                'ends_at' => $sitting->ends_at->copy()->addSeconds($seconds),
            ]);
        });

        RegistrationLog::record($sitting->exam_id, 'sitting_resumed', $sitting->name.' · paused for '.$this->minutes($seconds));

        return $seconds;
    }

    // ---- Internals -----------------------------------------------------------------------------------------------

    /** @return array{mode: string, position: int, seconds: int, gap: int, outage_likely: bool} */
    private function apply(Attempt $attempt, int $seconds): array
    {
        $plan = $this->plan($attempt);

        if ($plan['mode'] === null) {
            throw new \DomainException($plan['why']);
        }

        if ($plan['whole']) {
            return $this->applyWholeExam($attempt, $plan, $seconds);
        }

        /** @var AttemptQuestion $aq */
        $aq = $plan['question'];

        // Never more than one full timer for the question, and never less than a few seconds
        $seconds = max(5, min($seconds, $aq->seconds_allowed));
        $deadline = now()->addSeconds($seconds);

        if ($plan['mode'] === 'extend') {
            // A question that is still running is never made shorter
            $aq->update(['deadline_at' => $aq->deadline_at && $aq->deadline_at->gt($deadline) ? $aq->deadline_at : $deadline]);
        } else {
            if ($plan['mode'] === 'reopen_submitted') {
                Result::where('attempt_id', $attempt->id)->delete();   // rebuilt when the exam is finished again
                $attempt->update(['status' => 'in_progress', 'submitted_at' => null, 'submit_reason' => null]);
                $attempt->registration->update(['status' => 'in_progress']);
            } else {
                // The next question was started when the candidate reconnected; it starts again after this one
                $attempt->questions()->where('status', 'pending')->where('position', '>', $aq->position)
                    ->update(['served_at' => null, 'deadline_at' => null]);
            }

            // The saved answer is kept: the candidate can keep or change it
            $aq->update(['status' => 'pending', 'is_correct' => null, 'marks_awarded' => null, 'deadline_at' => $deadline]);
        }

        $this->keepPinUsable($attempt);

        return ['mode' => $plan['mode'], 'position' => $aq->position, 'seconds' => $seconds, 'gap' => $plan['gap'], 'outage_likely' => $plan['likely']];
    }

    // ---- One time limit for the whole exam ----

    /**
     * The exam's own deadline is what runs out. extend_exam adds time to it, whether it is still running or ran out
     * before the exam was handed in; reopen_exam opens an exam that was handed in because its time ran out.
     */
    private function planWholeExam(Attempt $attempt): array
    {
        $on = $attempt->questions()->where('position', max(1, (int) $attempt->current_position))->first() ?? $attempt->questions()->first();

        if ($attempt->status === 'submitted') {
            if ($attempt->registration->exam->results_released_at) {
                return $this->none('The results have been released. Time can no longer be given back here. If it is a fair complaint, the '.OrgType::person().' can ask for a remark.');
            }
            if ($attempt->submit_reason !== 'time_expired' || ! $attempt->deadline_at) {
                return $this->none('This '.OrgType::person().' handed the exam in themselves, so no time was lost.');
            }

            return $this->found('reopen_exam', $on, max(0, $attempt->submitted_at->getTimestamp() - $attempt->deadline_at->getTimestamp()), true);
        }

        if ($attempt->status !== 'in_progress') {
            return $this->none('This attempt is not in progress.');
        }
        if (! $attempt->deadline_at) {
            return $this->none('The '.OrgType::person().' has not started the clock yet, so no time has been used.');
        }

        $gap = $attempt->deadline_at->lte(now()) ? now()->getTimestamp() - $attempt->deadline_at->getTimestamp() : 0;

        return $this->found('extend_exam', $on, $gap, true);
    }

    /** @return array{mode: string, position: int, seconds: int, gap: int, outage_likely: bool} */
    private function applyWholeExam(Attempt $attempt, array $plan, int $seconds): array
    {
        $seconds = max(5, min($seconds, $plan['cap']));

        if ($plan['mode'] === 'reopen_exam') {
            Result::where('attempt_id', $attempt->id)->delete();   // rebuilt when the exam is handed in again
            // What was still open when the time ran out opens again, with the answers saved
            $attempt->questions()->where('status', 'timed_out')->update(['status' => 'pending', 'is_correct' => null, 'marks_awarded' => null]);
            $attempt->update(['status' => 'in_progress', 'submitted_at' => null, 'submit_reason' => null, 'deadline_at' => now()->addSeconds($seconds)]);
            $attempt->registration->update(['status' => 'in_progress']);
        } else {
            // Time is added from now if the clock had already run out, so the candidate really gets it
            $from = $attempt->deadline_at->gt(now()) ? $attempt->deadline_at : now();
            $attempt->update(['deadline_at' => $from->copy()->addSeconds($seconds)]);
        }

        $this->keepPinUsable($attempt);

        return ['mode' => $plan['mode'], 'position' => (int) $plan['question']?->position, 'seconds' => $seconds, 'gap' => $plan['gap'], 'outage_likely' => $plan['likely']];
    }

    /** Let them sign in again if their PIN would otherwise be about to run out. */
    private function keepPinUsable(Attempt $attempt): void
    {
        $registration = $attempt->registration;
        $floor = now()->addMinutes(Settings::int('exam.pin_grace_minutes'));
        if ($registration->pin_expires_at && $registration->pin_expires_at->lt($floor)) {
            $registration->update(['pin_expires_at' => $floor]);
        }
    }

    private function record(Attempt $attempt, User $by, string $type, array $done, string $reason): void
    {
        $this->event($attempt, $by, $type, $done + ['reason' => $reason]);
    }

    private function event(Attempt $attempt, User $by, string $type, array $meta): void
    {
        AttemptEvent::create(['attempt_id' => $attempt->id, 'event_type' => $type, 'meta' => $meta, 'recorded_by' => $by->id]);
    }

    private function requireOpenSitting(Attempt $attempt): void
    {
        $sitting = $attempt->registration->examSession;

        if (! $sitting || $sitting->status === 'closed') {
            throw new \DomainException('This sitting is closed.');
        }
        if ($sitting->isPaused()) {
            throw new \DomainException('The sitting is paused. Resume it first. The clocks are already stopped.');
        }
    }

    private function inProgress(ExamSession $sitting)
    {
        return Attempt::whereHas('registration', fn ($q) => $q->where('exam_session_id', $sitting->id))->where('status', 'in_progress')->get();
    }

    private function none(string $why): array
    {
        return ['mode' => null, 'question' => null, 'why' => $why, 'gap' => 0, 'likely' => false, 'whole' => false, 'cap' => 0];
    }

    /**
     * cap: the most that can be given at once: one full timer for the question, or, with one time limit for the
     * whole exam, up to an hour.
     */
    private function found(string $mode, AttemptQuestion $question, int $gap, bool $whole = false): array
    {
        return ['mode' => $mode, 'question' => $question, 'why' => null, 'gap' => $gap, 'likely' => $gap >= self::OUTAGE_GAP_SECONDS,
            'whole' => $whole, 'cap' => $whole ? self::WHOLE_EXAM_CAP_SECONDS : (int) $question->seconds_allowed];
    }

    /** Seconds between a timed-out question's deadline and the moment the server closed it. */
    private function closedLate(AttemptQuestion $aq): int
    {
        return $aq->deadline_at && $aq->updated_at ? max(0, $aq->updated_at->getTimestamp() - $aq->deadline_at->getTimestamp()) : 0;
    }

    private function minutes(int $seconds): string
    {
        return $seconds >= 60 ? round($seconds / 60, 1).' minutes' : $seconds.' seconds';
    }
}
