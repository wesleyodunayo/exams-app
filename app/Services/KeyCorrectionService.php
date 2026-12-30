<?php

namespace App\Services;

use App\Mail\ResultCorrectedMail;
use App\Models\AnswerKeyCorrection;
use App\Models\Appeal;
use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamPaperQuestion;
use App\Models\Question;
use App\Models\User;
use App\Support\Audit;
use App\Support\MailBudget;
use App\Support\MailGate;
use App\Support\OrgType;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Correct the answer key of one question for one exam, mark everyone who met it again and rebuild ranks.
 * The bank question is never edited: the correction is stored on its own and scoring prefers it.
 * Preview runs the whole correction inside a transaction and rolls it back, so what it shows is exact.
 */
class KeyCorrectionService
{
    public function __construct(private AttemptService $attempts, private RankingService $ranking) {}

    /**
     * @param  array<int, int|string>  $newOptionIds
     * @return array<int, int> the cleaned, sorted ids
     *
     * @throws \DomainException
     */
    public function validate(Exam $exam, Question $question, array $newOptionIds): array
    {
        $question->loadMissing('options');

        $new = collect($newOptionIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        if (! $new) {
            throw new \DomainException('Choose the correct answer.');
        }

        if (array_diff($new, $question->options->pluck('id')->map(fn ($id) => (int) $id)->all())) {
            throw new \DomainException('Those options do not belong to this question.');
        }

        if ($question->type !== 'multi_select' && count($new) !== 1) {
            throw new \DomainException('This kind of question has exactly one correct answer.');
        }

        if ($new === AnswerKeyCorrection::correctOptionIds($exam->id, $question->id)) {
            throw new \DomainException('That is already the answer key. Choose a different answer.');
        }

        if (! $this->wasAsked($exam, $question)) {
            throw new \DomainException('This question was not asked in this exam.');
        }

        return $new;
    }

    /**
     * What a correction would do, without keeping any of it.
     *
     * @return array{attempts: int, changed: Collection, passed_to_failed: int, failed_to_passed: int}
     */
    public function preview(Exam $exam, Question $question, array $newOptionIds): array
    {
        $new = $this->validate($exam, $question, $newOptionIds);

        DB::beginTransaction();

        try {
            return $this->execute($exam, $question, $new, 'preview', null, null)['summary'];
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Save the correction and everything it changes.
     *
     * @return array{correction: AnswerKeyCorrection, summary: array, held_by_limit: int}
     */
    public function apply(Exam $exam, Question $question, array $newOptionIds, string $reason, ?Appeal $appeal, User $by, bool $notify = false): array
    {
        $reason = trim($reason);

        if (mb_strlen($reason) < 10) {
            throw new \DomainException('Write the reason in at least 10 characters. It goes in the audit log.');
        }

        $new = $this->validate($exam, $question, $newOptionIds);

        $done = DB::transaction(fn () => $this->execute($exam, $question, $new, $reason, $appeal, $by));

        $summary = $done['summary'];
        $correction = $done['correction'];

        Audit::record('appeal.key_corrected', 'results', 'Corrected an answer key · '.$exam->title.' · '.$summary['changed']->count().' result(s) changed', [
            'actor' => $by,
            'subject_type' => 'question',
            'subject_id' => $question->id,
            'subject_label' => 'Question #'.$question->id,
            'exam_id' => $exam->id,
            'reason' => $reason,
            'meta' => [
                'old' => $correction->old_option_ids, 'new' => $correction->new_option_ids,
                'attempts_rescored' => $summary['attempts'], 'results_changed' => $summary['changed']->count(),
                'appeal' => $appeal?->reference,
            ],
        ]);

        $done['held_by_limit'] = $notify ? $this->tell($exam, $summary['changed']) : 0;

        return $done;
    }

    // ---- Internals

    /** Does this question appear on any paper of this exam's sittings? */
    private function wasAsked(Exam $exam, Question $question): bool
    {
        return ExamPaperQuestion::where('question_id', $question->id)
            ->whereHas('paper.session', fn ($q) => $q->where('exam_id', $exam->id))
            ->exists();
    }

    /** @return array{correction: AnswerKeyCorrection, summary: array} */
    private function execute(Exam $exam, Question $question, array $new, string $reason, ?Appeal $appeal, ?User $by): array
    {
        $correction = AnswerKeyCorrection::create([
            'exam_id' => $exam->id,
            'question_id' => $question->id,
            'old_option_ids' => AnswerKeyCorrection::correctOptionIds($exam->id, $question->id),
            'new_option_ids' => $new,
            'reason' => $reason,
            'appeal_id' => $appeal?->id,
            'corrected_by' => $by?->id,
        ]);

        // Every submitted attempt in this exam that was asked the question
        $attempts = Attempt::where('status', 'submitted')
            ->whereHas('registration', fn ($q) => $q->where('exam_id', $exam->id))
            ->whereHas('questions.paperQuestion', fn ($q) => $q->where('question_id', $question->id))
            ->with(['registration', 'result'])
            ->get();

        $changed = collect();

        foreach ($attempts as $attempt) {
            $before = AttemptService::snapshot($attempt->result);
            $after = AttemptService::snapshot($this->attempts->rescore($attempt));

            if ($before != $after) {
                $changed->push(['registration' => $attempt->registration, 'before' => $before, 'after' => $after]);
            }
        }

        if ($exam->results_released_at) {
            $this->ranking->persist($exam);
        }

        $correction->update(['attempts_rescored' => $attempts->count(), 'results_changed' => $changed->count()]);

        return [
            'correction' => $correction,
            'summary' => [
                'attempts' => $attempts->count(),
                'changed' => $changed,
                'passed_to_failed' => $changed->filter(fn ($c) => $c['before']['passed'] && ! $c['after']['passed'])->count(),
                'failed_to_passed' => $changed->filter(fn ($c) => ! $c['before']['passed'] && $c['after']['passed'])->count(),
            ],
        ];
    }

    /**
     * Email the people whose result changed. Only when results are out and the exam shows candidates something.
     * Stops at the "Bulk emails per day" limit; the rest see the change next time they look.
     *
     * @return int how many were not emailed because of the daily limit
     */
    private function tell(Exam $exam, Collection $changed): int
    {
        if (! MailGate::enabled() || ! $exam->results_released_at || $exam->result_release === 'hidden') {
            return 0;
        }

        $held = 0;

        foreach ($changed as $row) {
            $registration = $row['registration'];
            $candidate = $registration->candidate;

            if (! $candidate || blank($candidate->email)) {
                continue;
            }

            if (! MailBudget::canSendNotice()) {
                $held++;

                continue;
            }

            [$url, $howTo] = $registration->candidate_type === 'applicant'
                ? [route('intern.login'), 'Sign in to your internship application to see it.']
                : [route('myresults.request'), 'Open the link and enter your '.OrgType::idWord().' with the PIN from your exam slip. If you lost the PIN, you can ask for a one-time code by email on the same page.'];

            try {
                Mail::to($candidate->email)->send(new ResultCorrectedMail($candidate->first_name, $exam->title, $url, $howTo));
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $held;
    }
}
