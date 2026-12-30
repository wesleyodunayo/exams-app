<?php

namespace App\Services;

use App\Enums\StaffRight;
use App\Models\Result;
use App\Models\ResultDeduction;
use App\Models\User;
use App\Support\Audit;
use App\Support\HallPackage;
use App\Support\OrgType;
use Illuminate\Support\Facades\DB;

/**
 * Taking marks off a result by hand, for example for a long time away from the exam tab, and giving
 * them back. The answers' own score never changes. Whoever has the right (StaffRight::DeductMarks) may do
 * it on any result: exam officers and super admins have it, and it can be given to anyone.
 */
class ScoreDeductions
{
    public function __construct(
        private AttemptService $attempts,
        private RankingService $ranking,
    ) {}

    /** Whether the person's rights let them take marks off results at all. */
    public function allows(User $user): bool
    {
        return $user->hasRight(StaffRight::DeductMarks);
    }

    /** Why the person cannot take marks off or give them back now, or null when they can. */
    public function blockedReason(User $user): ?string
    {
        if (! $this->allows($user)) {
            return 'You cannot take marks off this result.';
        }
        // The results file from a hall does not carry deductions
        if (HallPackage::state() !== null) {
            return 'Marks cannot be taken off on the exam hall\'s computer. Do it online once the results are back.';
        }

        return null;
    }

    /** Whether the person can give back this deduction: the exams office any, everyone else only their own. */
    public function mayCancel(User $user, ResultDeduction $deduction): bool
    {
        return ! $deduction->isCancelled()
            && ($this->isExamOffice($user) || $deduction->made_by === $user->id)
            && $this->blockedReason($user) === null;
    }

    /** @throws \DomainException when the marks cannot be taken off */
    public function deduct(Result $result, User $by, float $marks, string $reason): ResultDeduction
    {
        return DB::transaction(function () use ($result, $by, $marks, $reason) {
            $result = Result::whereKey($result->id)->lockForUpdate()->firstOrFail();
            $before = (float) $result->total_marks;

            if ($blocked = $this->blockedReason($by)) {
                throw new \DomainException($blocked);
            }
            if ($marks <= 0 || $marks > $before) {
                throw new \DomainException('Take off more than 0 and at most '.self::number($before).', the score as it stands.');
            }

            $deduction = $result->deductions()->create([
                'marks' => $marks,
                'reason' => trim($reason),
                'made_as' => $this->isExamOffice($by) ? 'exam_office' : 'staff',
                'made_by' => $by->id,
            ]);
            $after = $this->workOutAgain($result);

            $this->audit('results.marks_deducted', 'Took '.self::marksWord($marks).' off a result', $result, $by, $deduction, $deduction->reason, $before, $after);

            return $deduction;
        });
    }

    /** @throws \DomainException when the marks cannot be given back */
    public function cancel(ResultDeduction $deduction, User $by, string $reason): void
    {
        DB::transaction(function () use ($deduction, $by, $reason) {
            $result = Result::whereKey($deduction->result_id)->lockForUpdate()->firstOrFail();
            $deduction->refresh()->setRelation('result', $result);
            $before = (float) $result->total_marks;

            if ($deduction->isCancelled()) {
                throw new \DomainException('These marks have been given back already.');
            }
            if (! $this->mayCancel($by, $deduction)) {
                throw new \DomainException($this->blockedReason($by) ?? 'Only the exams office can give back marks someone else took off.');
            }

            $deduction->update(['cancelled_at' => now(), 'cancelled_by' => $by->id, 'cancel_reason' => trim($reason)]);
            $after = $this->workOutAgain($result);

            $this->audit('results.deduction_cancelled', 'Gave back '.self::marksWord((float) $deduction->marks).' on a result', $result, $by, $deduction, $deduction->cancel_reason, $before, $after);
        });
    }

    /** Those who manage results. */
    private function isExamOffice(User $user): bool
    {
        return $user->hasRight(StaffRight::ManageResults);
    }

    /** Works out the result and its rank. Returns the new total. */
    private function workOutAgain(Result $result): float
    {
        $this->attempts->rescore($result->attempt);
        $result->refresh()->loadMissing('exam');

        if ($result->exam->results_released_at) {
            $this->ranking->persist($result->exam);
        }

        return (float) $result->total_marks;
    }

    private function audit(string $action, string $summary, Result $result, User $by, ResultDeduction $deduction, string $reason, float $before, float $after): void
    {
        $candidate = $result->registration->candidate;
        $label = (string) ($candidate?->file_number ?? $candidate?->application_number ?? OrgType::person().' '.$result->exam_registration_id);

        Audit::record($action, 'results', "{$summary} · {$label} · {$result->exam->title}", [
            'actor' => $by,
            'subject_type' => 'registration',
            'subject_id' => $result->exam_registration_id,
            'subject_label' => $label,
            'exam_id' => $result->exam_id,
            'reason' => $reason,
            'meta' => ['marks' => (float) $deduction->marks, 'as' => $deduction->made_as, 'total_before' => $before, 'total_after' => $after],
        ]);
    }

    private static function marksWord(float $marks): string
    {
        return self::number($marks).' mark'.($marks == 1 ? '' : 's');
    }

    private static function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}
