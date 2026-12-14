<?php

namespace App\Support;

use App\Enums\StaffRole;
use App\Models\Appeal;
use App\Models\Applicant;
use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Models\PracticeQuestion;
use App\Models\Question;
use App\Models\Result;
use App\Models\User;
use App\Services\AttemptService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What the staff dashboard shows each role: a few live figures, what needs doing now,
 * and the sittings coming up. Only what that role can act on or open.
 */
class StaffDashboard
{
    public function __construct(private User $user, private StaffRole $role) {}

    private function manages(): bool
    {
        return in_array($this->role, [StaffRole::ExamOfficer, StaffRole::SuperAdmin], true);
    }

    private function invigilates(): bool
    {
        return $this->manages() || $this->role === StaffRole::Invigilator;
    }

    /**
     * Live figures across the top, each linking to where it can be acted on.
     *
     * @return list<array{label: string, value: int, sub: ?string, route: string, tone: ?string}>
     */
    public function stats(): array
    {
        $stats = [];

        if ($this->invigilates()) {
            $today = $this->todaysSittings();
            $registered = ExamRegistration::whereIn('exam_session_id', $today->pluck('id'))->where('status', '!=', 'removed')->count();
            $arrived = ExamRegistration::whereIn('exam_session_id', $today->pluck('id'))->whereNotIn('status', ['removed', 'assigned', 'absent'])->count();
            $stats[] = ['label' => 'Sittings today', 'value' => $today->count(), 'sub' => $registered > 0 ? $arrived.' of '.$registered.' arrived' : null, 'route' => route('invigilator.sittings.index'), 'tone' => null];
        }

        if ($this->manages()) {
            $toReview = Applicant::where('status', 'submitted')->count();
            $stats[] = ['label' => 'Intern applications to review', 'value' => $toReview, 'sub' => null, 'route' => route('officer.applicants.index', ['status' => 'submitted']), 'tone' => $toReview > 0 ? 'warn' : null];
        }

        if (in_array($this->role, [StaffRole::ExamOfficer, StaffRole::SuperAdmin, StaffRole::Reviewer], true)) {
            $inReview = Question::visibleTo($this->user)->where('status', 'in_review')->count();
            $stats[] = ['label' => 'Questions waiting for review', 'value' => $inReview, 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => $inReview > 0 && $this->role === StaffRole::Reviewer ? 'warn' : null];
            $stats[] = ['label' => 'Approved questions in the bank', 'value' => Question::visibleTo($this->user)->where('status', 'approved')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'approved']), 'tone' => null];
        }

        if ($this->role === StaffRole::Author) {
            $mine = Question::where('created_by', $this->user->id);
            $stats[] = ['label' => 'My drafts', 'value' => (clone $mine)->where('status', 'draft')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'draft']), 'tone' => null];
            $stats[] = ['label' => 'Waiting for review', 'value' => (clone $mine)->where('status', 'in_review')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => null];
            $stats[] = ['label' => 'Approved', 'value' => (clone $mine)->where('status', 'approved')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'approved']), 'tone' => null];
        }

        if ($this->manages() || $this->role === StaffRole::Committee) {
            $unreleased = $this->examsWithUnreleasedResults()->count();
            $stats[] = ['label' => 'Exams with results not yet released', 'value' => $unreleased, 'sub' => null, 'route' => route('results.index'), 'tone' => null];
            $waiting = Appeal::waitingCount();
            $stats[] = ['label' => 'Remark requests waiting', 'value' => $waiting, 'sub' => null, 'route' => route('appeals.index'), 'tone' => $waiting > 0 ? 'warn' : null];
        }

        return array_slice($stats, 0, 4);
    }

    /**
     * Things to do now, most urgent first. Empty means all clear.
     *
     * @return list<array{text: string, detail: ?string, route: string, tone: 'bad'|'warn'|'info'}>
     */
    public function attention(): array
    {
        $items = [];

        if ($this->invigilates()) {
            $unready = $this->upcomingSittings()->reject(fn ($s) => $s->paper?->isFrozen());
            if ($unready->isNotEmpty()) {
                $first = $unready->first();
                $items[] = [
                    'text' => $unready->count().' '.Str::plural('sitting', $unready->count()).' in the next week '.($unready->count() === 1 ? 'has' : 'have').' no frozen paper',
                    'detail' => 'Candidates cannot start until it is frozen. First: '.$first->exam->title.', '.$first->starts_at->format('D j M, g:i A').'.',
                    'route' => $this->manages() ? route('officer.exams.sittings.index', $first->exam) : route('invigilator.sittings.index'),
                    'tone' => $first->starts_at->isToday() ? 'bad' : 'warn',
                ];
            }
        }

        if ($this->manages()) {
            $abandoned = app(AttemptService::class)->unfinished()->where('abandoned', true);
            if ($abandoned->isNotEmpty()) {
                $exam = $abandoned->first()['attempt']->registration->exam;
                $items[] = [
                    'text' => $abandoned->count().' unfinished '.Str::plural('exam', $abandoned->count()).' left by candidates who did not come back',
                    'detail' => 'They hold up releasing results. Submit them from the results page.',
                    'route' => route('results.exams.show', $exam), 'tone' => 'warn',
                ];
            }

            if (($applicants = Applicant::where('status', 'submitted')->count()) > 0) {
                $items[] = ['text' => $applicants.' intern '.Str::plural('application', $applicants).' waiting for review', 'detail' => null, 'route' => route('officer.applicants.index', ['status' => 'submitted']), 'tone' => 'info'];
            }

            if (($exams = Exam::where('status', 'in_review')->count()) > 0) {
                $items[] = ['text' => $exams.' '.Str::plural('exam', $exams).' waiting for approval', 'detail' => null, 'route' => route('officer.exams.index', ['status' => 'in_review']), 'tone' => 'info'];
            }
        }

        if ($this->role === StaffRole::Reviewer && ($n = Question::visibleTo($this->user)->where('status', 'in_review')->count()) > 0) {
            $items[] = ['text' => $n.' '.Str::plural('question', $n).' waiting for your review', 'detail' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => 'info'];
        }

        if ($this->role === StaffRole::Author && ($n = Question::where('created_by', $this->user->id)->where('status', 'draft')->whereNotNull('review_note')->count()) > 0) {
            $items[] = ['text' => $n.' of your questions came back from review', 'detail' => 'Read the reviewer\'s note, fix the question and send it again.', 'route' => route('bank.questions.index', ['status' => 'draft']), 'tone' => 'warn'];
        }

        if (($this->manages() || $this->role === StaffRole::Committee) && ($n = Appeal::waitingCount()) > 0) {
            $items[] = ['text' => $n.' remark '.Str::plural('request', $n).' to check', 'detail' => null, 'route' => route('appeals.index'), 'tone' => 'info'];
        }

        if ($this->role === StaffRole::SuperAdmin && ! DatabaseBackup::isConfigured()) {
            $items[] = ['text' => 'Backups are not set up', 'detail' => 'Set BACKUP_PASSWORD on the server so results can be backed up.', 'route' => route('admin.settings.edit'), 'tone' => 'warn'];
        }

        if ($this->manages() && ! PracticeQuestion::where('is_active', true)->exists()) {
            $items[] = ['text' => 'The practice exam is switched off', 'detail' => 'No practice question is in use.', 'route' => route('officer.practice.index'), 'tone' => 'info'];
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return $items;
    }

    /**
     * Sittings from today to a week ahead, for the people who run exam day.
     *
     * @return Collection<int, ExamSession>
     */
    public function upcomingSittings(): Collection
    {
        if (! $this->invigilates()) {
            return collect();
        }

        return $this->cache['upcoming'] ??= ExamSession::with('exam', 'paper')
            ->where('status', '!=', 'closed')
            ->where('ends_at', '>=', now())
            ->where('starts_at', '<=', now()->addDays(7))
            ->orderBy('starts_at')
            ->get();
    }

    /** @var array<string, mixed> */
    private array $cache = [];

    /** @return Collection<int, ExamSession> */
    private function todaysSittings(): Collection
    {
        return ExamSession::where('status', '!=', 'closed')
            ->where(fn ($q) => $q->whereDate('starts_at', today())->orWhere(fn ($q) => $q->where('starts_at', '<=', now())->where('ends_at', '>=', now())))
            ->get(['id']);
    }

    /** @return Collection<int, int> exam ids */
    private function examsWithUnreleasedResults(): Collection
    {
        return Result::query()->whereIn('exam_id', Exam::whereNull('results_released_at')->select('id'))->distinct()->pluck('exam_id');
    }
}
