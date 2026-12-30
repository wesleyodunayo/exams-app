<?php

namespace App\Services;

use App\Mail\AppealDecidedMail;
use App\Models\Appeal;
use App\Models\ExamRegistration;
use App\Models\Result;
use App\Models\User;
use App\Support\Audit;
use App\Support\MailGate;
use App\Support\OrgType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * A request to check a result: opened by the candidate or logged by the exam office, checked,
 * then decided with a note the candidate can read. Nothing here edits what a candidate answered.
 */
class AppealService
{
    public function __construct(private AttemptService $attempts, private RankingService $ranking) {}

    /**
     * @param  string  $via  candidate or office
     *
     * @throws \DomainException when a request cannot be made
     */
    public function open(ExamRegistration $registration, string $category, ?string $details, string $via, ?User $by = null): Appeal
    {
        $result = Result::where('exam_registration_id', $registration->id)->with('exam')->latest('id')->first();

        if (! $result) {
            throw new \DomainException('There is no result to check for this registration.');
        }

        if ($reason = Appeal::blockedReason($result, $via === 'office')) {
            throw new \DomainException($reason);
        }

        $appeal = DB::transaction(function () use ($registration, $result, $category, $details, $via, $by) {
            $appeal = Appeal::create([
                'exam_id' => $result->exam_id,
                'exam_registration_id' => $registration->id,
                'category' => $category,
                'details' => filled($details) ? trim($details) : null,
                'raised_via' => $via,
                'raised_by' => $via === 'office' ? $by?->id : null,
                'status' => 'open',
                'submitted_at' => now(),
            ]);

            $appeal->update(['reference' => sprintf('RM-%s-%04d', now()->format('Y'), $appeal->id)]);

            return $appeal;
        });

        $this->audit('appeal.opened', $appeal, $via === 'office'
            ? 'Logged a remark request for '.OrgType::aPerson().' · '.$appeal->reference
            : 'Asked for a remark · '.$appeal->reference, [
                'actor' => $by, 'meta' => ['category' => $category, 'via' => $via],
            ]);

        return $appeal;
    }

    /** Take the request on. The result as it stands now is kept, so the decision can say whether it changed. */
    public function startReview(Appeal $appeal, User $by): Appeal
    {
        if ($appeal->isDecided()) {
            throw new \DomainException('This request has already been decided.');
        }

        if ($appeal->isInReview()) {
            return $appeal;
        }

        $appeal->update([
            'status' => 'in_review',
            'reviewer_id' => $by->id,
            'review_started_at' => now(),
            'result_before' => AttemptService::snapshot($this->result($appeal)),
        ]);

        $this->audit('appeal.review_started', $appeal, 'Started checking · '.$appeal->reference, ['actor' => $by]);

        return $appeal;
    }

    /**
     * Mark the candidate's attempt again from the saved answers, then rebuild ranks if results are out.
     *
     * @return array{before: ?array, after: ?array}
     */
    public function rescore(Appeal $appeal, User $by): array
    {
        if ($appeal->isDecided()) {
            throw new \DomainException('This request has already been decided.');
        }

        $attempt = $this->attempt($appeal);
        if (! $attempt) {
            throw new \DomainException('This '.OrgType::person().' has no submitted attempt to mark again.');
        }

        $this->startReview($appeal, $by);

        $before = AttemptService::snapshot($this->result($appeal));

        DB::transaction(function () use ($appeal, $attempt) {
            $this->attempts->rescore($attempt);

            if ($appeal->exam->results_released_at) {
                $this->ranking->persist($appeal->exam);
            }
        });

        $after = AttemptService::snapshot($this->result($appeal));

        $changed = $before !== $after;
        $this->audit('appeal.rescored', $appeal, 'Marked the attempt again · '.$appeal->reference.($changed ? ' · result changed' : ' · result unchanged'), [
            'actor' => $by, 'meta' => ['before' => $before, 'after' => $after],
        ]);

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Record the decision. The note is what the candidate reads. Saying the result was corrected is
     * refused unless the result really has changed since the check began.
     *
     * @throws \DomainException
     */
    public function decide(Appeal $appeal, User $by, string $outcome, string $note): Appeal
    {
        $note = trim($note);

        if ($appeal->isDecided()) {
            throw new \DomainException('This request has already been decided.');
        }

        if (! array_key_exists($outcome, Appeal::OUTCOMES)) {
            throw new \DomainException('Choose what was decided.');
        }

        if (mb_strlen($note) < 10) {
            throw new \DomainException('Write a note of at least 10 characters. The '.OrgType::person().' reads it.');
        }

        $this->startReview($appeal, $by);
        $appeal->refresh();

        $after = AttemptService::snapshot($this->result($appeal));

        if ($outcome === 'result_corrected' && $appeal->result_before == $after) {
            throw new \DomainException('The result has not changed since the check began, so it cannot be recorded as corrected. Mark the attempt again or correct an answer key first, or choose "Result stands".');
        }

        $appeal->update([
            'status' => 'decided',
            'outcome' => $outcome,
            'decision_note' => $note,
            'decided_by' => $by->id,
            'decided_at' => now(),
            'result_after' => $after,
        ]);

        $this->audit('appeal.decided', $appeal, 'Decided: '.mb_strtolower(Appeal::OUTCOMES[$outcome]).' · '.$appeal->reference, [
            'actor' => $by, 'meta' => ['outcome' => $outcome, 'before' => $appeal->result_before, 'after' => $after],
        ]);

        $this->tell($appeal);

        return $appeal;
    }

    // ---- Helpers

    private function result(Appeal $appeal): ?Result
    {
        return Result::where('exam_registration_id', $appeal->exam_registration_id)->latest('id')->first();
    }

    private function attempt(Appeal $appeal)
    {
        return $this->result($appeal)?->attempt;
    }

    /** Email the candidate that there is a decision. Never the score and never the note. */
    private function tell(Appeal $appeal): void
    {
        $registration = $appeal->registration()->first();
        $candidate = $registration?->candidate;

        if (! MailGate::enabled() || ! $candidate || blank($candidate->email)) {
            return;
        }

        [$url, $howTo] = $registration->candidate_type === 'applicant'
            ? [route('intern.login'), 'Sign in to your internship application to read it.']
            : [route('myresults.request'), 'Open the link and enter your '.OrgType::idWord().' with the PIN from your exam slip. If you lost the PIN, you can ask for a one-time code by email on the same page.'];

        try {
            Mail::to($candidate->email)->send(new AppealDecidedMail($candidate->first_name, $appeal->reference, $appeal->exam->title, $url, $howTo));
        } catch (Throwable $e) {
            report($e); // a mail problem must not undo a decision
        }
    }

    private function audit(string $action, Appeal $appeal, string $summary, array $extra = []): void
    {
        $registration = $appeal->registration()->first();
        $candidate = $registration?->candidate;

        Audit::record($action, 'results', $summary, $extra + [
            'subject_type' => 'registration',
            'subject_id' => $appeal->exam_registration_id,
            'subject_label' => $candidate?->file_number ?? $candidate?->application_number,
            'exam_id' => $appeal->exam_id,
        ]);
    }
}
