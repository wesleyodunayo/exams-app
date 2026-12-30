<?php

namespace App\Support;

use App\Enums\StaffRight;
use App\Enums\StaffRole;
use App\Models\Appeal;
use App\Models\Applicant;
use App\Models\Attempt;
use App\Models\EligibleList;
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
 * What the staff dashboard shows each person: a few live figures, what needs doing now,
 * and the sittings coming up. Only what their rights let them act on or open.
 */
class StaffDashboard
{
    public function __construct(private User $user, private ?ExamAnalytics $analytics = null) {}

    /** The figures for a chosen period, for those who see results; null for everyone else. */
    public function analytics(): ?ExamAnalytics
    {
        return $this->user->hasRight(StaffRight::ViewResults) ? ($this->analytics ??= new ExamAnalytics) : null;
    }

    private function manages(): bool
    {
        return $this->user->hasRight(StaffRight::ManageExams);
    }

    private function invigilates(): bool
    {
        return $this->user->hasRight(StaffRight::RunSittings);
    }

    /** Someone who writes questions as an author, and sees only their own. */
    private function onlyWrites(): bool
    {
        return $this->user->hasStaffRole(StaffRole::Author) && $this->user->hasRight(StaffRight::WriteQuestions) && ! $this->user->seesAllQuestions();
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

        if ($this->user->hasRight(StaffRight::ManageApplicants)) {
            $toReview = Applicant::where('status', 'submitted')->count();
            $stats[] = ['label' => 'Intern applications to review', 'value' => $toReview, 'sub' => null, 'route' => route('officer.applicants.index', ['status' => 'submitted']), 'tone' => $toReview > 0 ? 'warn' : null];
        }

        if ($this->user->hasRight(StaffRight::ReviewQuestions)) {
            $inReview = Question::visibleTo($this->user)->where('status', 'in_review')->count();
            $stats[] = ['label' => 'Questions waiting for review', 'value' => $inReview, 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => $inReview > 0 && ! $this->user->hasRight(StaffRight::ManageQuestions) ? 'warn' : null];
            $stats[] = ['label' => 'Approved questions in the bank', 'value' => Question::visibleTo($this->user)->where('status', 'approved')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'approved']), 'tone' => null];
        }

        if ($this->onlyWrites()) {
            $mine = Question::where('created_by', $this->user->id);
            $stats[] = ['label' => 'My drafts', 'value' => (clone $mine)->where('status', 'draft')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'draft']), 'tone' => null];
            $stats[] = ['label' => 'Waiting for review', 'value' => (clone $mine)->where('status', 'in_review')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => null];
            $stats[] = ['label' => 'Approved', 'value' => (clone $mine)->where('status', 'approved')->count(), 'sub' => null, 'route' => route('bank.questions.index', ['status' => 'approved']), 'tone' => null];
        }

        if ($this->user->hasRight(StaffRight::ViewResults)) {
            $unreleased = $this->examsWithUnreleasedResults()->count();
            $stats[] = ['label' => 'Exams with results not yet released', 'value' => $unreleased, 'sub' => null, 'route' => route('results.index'), 'tone' => null];
            $waiting = Appeal::waitingCount();
            $stats[] = ['label' => 'Remark requests waiting', 'value' => $waiting, 'sub' => null, 'route' => route('appeals.index'), 'tone' => $waiting > 0 ? 'warn' : null];
        }

        return array_slice($stats, 0, 4);
    }

    /**
     * The work waiting on the person, for the bell at the top of every page: what needs attention, less
     * reminders about how the system is set up, which would otherwise never leave the bell.
     *
     * @return list<array{text: string, detail: ?string, route: string, tone: 'bad'|'warn'|'info'}>
     */
    public function pending(): array
    {
        return array_values(array_filter($this->attention(), fn (array $item) => ! ($item['reminder'] ?? false)));
    }

    /**
     * Things to do now, most urgent first. Empty means all clear.
     *
     * @return list<array{text: string, detail: ?string, route: string, tone: 'bad'|'warn'|'info', reminder?: bool}>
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
                    'detail' => ucfirst(OrgType::people()).' cannot start until it is frozen. First: '.$first->exam->title.', '.$first->starts_at->format('D j M, g:i A').'.',
                    'route' => $this->manages() ? route('officer.exams.sittings.index', $first->exam) : route('invigilator.sittings.index'),
                    'tone' => $first->starts_at->isToday() ? 'bad' : 'warn',
                ];
            }
        }

        if ($this->user->hasRight(StaffRight::ManageResults)) {
            // Nobody is counted as gone before their sitting ends, so a running exam is not read on every page
            $mayBeAbandoned = Attempt::where('status', 'in_progress')->whereHas('registration.examSession', fn ($q) => $q->where('ends_at', '<', now()))->exists();
            $abandoned = $mayBeAbandoned ? app(AttemptService::class)->unfinished()->where('abandoned', true) : collect();
            if ($abandoned->isNotEmpty()) {
                $exam = $abandoned->first()['attempt']->registration->exam;
                $items[] = [
                    'text' => $abandoned->count().' unfinished '.Str::plural('exam', $abandoned->count()).' left by '.OrgType::people().' who did not come back',
                    'detail' => 'They hold up releasing results. Submit them from the results page.',
                    'route' => route('results.exams.show', $exam), 'tone' => 'warn',
                ];
            }

        }

        if ($this->user->hasRight(StaffRight::ManageApplicants)) {
            if (($applicants = Applicant::where('status', 'submitted')->count()) > 0) {
                $items[] = ['text' => $applicants.' intern '.Str::plural('application', $applicants).' waiting for review', 'detail' => null, 'route' => route('officer.applicants.index', ['status' => 'submitted']), 'tone' => 'info'];
            }

        }

        if ($this->manages()) {
            if (($exams = Exam::where('status', 'in_review')->count()) > 0) {
                $items[] = ['text' => $exams.' '.Str::plural('exam', $exams).' waiting for approval', 'detail' => null, 'route' => route('officer.exams.index', ['status' => 'in_review']), 'tone' => 'info'];
            }

            // Not the ones they imported or wrote themselves: a second person decides those, unless a super admin chooses to
            $lists = EligibleList::whereNull('approved_at')->whereHas('exam')
                ->unless($this->user->mayApproveOwnWork(), fn ($q) => $q->where('imported_by', '!=', $this->user->id))
                ->oldest('id')->get(['id', 'exam_id']);
            if ($lists->isNotEmpty()) {
                $items[] = ['text' => $lists->count().' '.OrgType::person().' '.Str::plural('list', $lists->count()).' waiting for approval', 'detail' => null, 'route' => route('officer.exams.candidates.index', $lists->first()->exam_id), 'tone' => 'info'];
            }

        }

        if ($this->user->hasRight(StaffRight::ReviewQuestions)) {
            $questions = Question::where('status', 'in_review')
                ->unless($this->user->mayApproveOwnWork(), fn ($q) => $q->where(fn ($q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $this->user->id)))
                ->count();
            if ($questions > 0) {
                $items[] = ['text' => $questions.' '.Str::plural('question', $questions).' waiting for '.($this->user->hasRight(StaffRight::ManageQuestions) ? '' : 'your ').'review', 'detail' => null, 'route' => route('bank.questions.index', ['status' => 'in_review']), 'tone' => 'info'];
            }
        }

        if (($this->user->hasRight(StaffRight::WriteQuestions) && ! $this->user->hasRight(StaffRight::ManageQuestions)) && ($n = Question::where('created_by', $this->user->id)->where('status', 'draft')->whereNotNull('review_note')->count()) > 0) {
            $items[] = ['text' => $n.' of your questions came back from review', 'detail' => 'Read the reviewer\'s note, fix the question and send it again.', 'route' => route('bank.questions.index', ['status' => 'draft']), 'tone' => 'warn'];
        }

        if ($this->user->hasRight(StaffRight::ViewResults) && ($n = Appeal::waitingCount()) > 0) {
            $items[] = ['text' => $n.' remark '.Str::plural('request', $n).' to check', 'detail' => null, 'route' => route('appeals.index'), 'tone' => 'info'];
        }

        if ($this->user->hasStaffRole(StaffRole::SuperAdmin) && ! DatabaseBackup::isConfigured()) {
            $items[] = ['text' => 'Backups are not set up', 'detail' => 'Set BACKUP_PASSWORD on the server so results can be backed up.', 'route' => route('admin.settings.edit'), 'tone' => 'warn', 'reminder' => true];
        }

        if ($this->user->hasRight(StaffRight::ManagePractice) && ! PracticeQuestion::where('is_active', true)->exists()) {
            $items[] = ['text' => 'The practice exam is switched off', 'detail' => 'No practice question is in use.', 'route' => route('officer.practice.index'), 'tone' => 'info', 'reminder' => true];
        }

        $order = ['bad' => 0, 'warn' => 1, 'info' => 2];
        usort($items, fn ($a, $b) => $order[$a['tone']] <=> $order[$b['tone']]);

        return $items;
    }

    /**
     * The charts this person sees, in order. Each has a title, a line under it, and what x-chart needs.
     *
     * @return list<array{key: string, title: string, subtitle: string, wide: bool, chart: array<string, mixed>}>
     */
    public function charts(): array
    {
        $charts = [];

        if ($analytics = $this->analytics()) {
            $period = Str::lower($analytics->periodLabel());
            $charts[] = ['key' => 'progress', 'wide' => false, 'title' => 'Exam day progress', 'subtitle' => OrgType::caption('dash_progress', ['period' => $period]), 'chart' => $analytics->progressChart()];
            $charts[] = ['key' => 'status', 'wide' => false, 'title' => ucfirst(OrgType::people()).' by status', 'subtitle' => OrgType::caption('dash_status'), 'chart' => $analytics->statusChart()];
            $charts[] = ['key' => 'by-exam', 'wide' => false, 'title' => 'Exams taken by exam', 'subtitle' => OrgType::caption('dash_by_exam', ['period' => $period]), 'chart' => $analytics->byExamChart()];
            $charts[] = $this->examsTakenChart();
            $charts[] = ['key' => 'scores', 'wide' => false, 'title' => 'Score spread', 'subtitle' => OrgType::caption('dash_scores', ['period' => $period]), 'chart' => $analytics->scoresChart()];
            $charts[] = $this->passRateChart();
        }

        if ($this->invigilates()) {
            $charts[] = $this->weekAheadChart();
        }

        if ($this->user->seesAllQuestions() || $this->onlyWrites()) {
            $charts[] = $this->bankChart();
        }

        return $charts;
    }

    /** Exams taken in each of the last 12 months, split into passed, failed and not marked yet. */
    private function examsTakenChart(): array
    {
        $from = now()->startOfMonth()->subMonths(11);
        $month = self::monthOf('attempts.started_at', (new Attempt)->getConnection()->getDriverName());

        $rows = Attempt::query()
            ->leftJoin('results', 'results.attempt_id', '=', 'attempts.id')
            ->where('attempts.status', '!=', 'void')
            ->where('attempts.started_at', '>=', $from)
            ->when($this->analytics()?->examId, fn ($q, int $examId) => $q->whereIn('attempts.exam_registration_id', ExamRegistration::where('exam_id', $examId)->select('id')))
            ->selectRaw("{$month} as month")
            ->selectRaw('sum(case when results.id is not null and results.passed then 1 else 0 end) as passed')
            ->selectRaw('sum(case when results.id is not null and not results.passed then 1 else 0 end) as failed')
            ->selectRaw('sum(case when results.id is null then 1 else 0 end) as waiting')
            ->groupBy('month')
            ->get()
            ->keyBy('month');

        $months = collect(range(0, 11))->map(fn (int $i) => $from->copy()->addMonths($i));
        $series = fn (string $column) => $months->map(fn ($m) => (int) ($rows[$m->format('Y-m')]->{$column} ?? 0))->all();

        return [
            'key' => 'exams-taken', 'wide' => true,
            'title' => 'Exams taken',
            'subtitle' => OrgType::caption('dash_outcomes'),
            'chart' => [
                'label' => 'Exams taken each month for the last year, by result',
                'type' => 'bar', 'stacked' => true,
                'labels' => $months->map(fn ($m, int $i) => $i === 0 || $m->month === 1 ? $m->format('M Y') : $m->format('M'))->all(),
                'series' => [
                    ['label' => 'Passed', 'data' => $series('passed'), 'colour' => 1],
                    ['label' => 'Failed', 'data' => $series('failed'), 'colour' => 2],
                    ['label' => 'Not marked yet', 'data' => $series('waiting'), 'colour' => 'muted'],
                ],
                'empty' => 'No one has taken an exam in the last year.',
            ],
        ];
    }

    /** The share of candidates who passed, for the exams marked most recently. */
    private function passRateChart(): array
    {
        $exams = Result::query()
            ->join('exams', 'exams.id', '=', 'results.exam_id')
            ->whereNull('exams.deleted_at')
            ->selectRaw('exams.title, exams.cycle_year, count(*) as sat, sum(case when results.passed then 1 else 0 end) as passed_count, max(results.created_at) as latest')
            ->groupBy('results.exam_id', 'exams.title', 'exams.cycle_year')
            ->orderByDesc('latest')
            ->limit(6)
            ->get();

        return [
            'key' => 'pass-rate', 'wide' => false,
            'title' => 'Pass rate',
            'subtitle' => OrgType::caption('dash_recent'),
            'chart' => [
                'label' => 'Share of '.OrgType::people().' who passed, for the exams marked most recently',
                'type' => 'hbar', 'unit' => '%', 'max' => 100,
                'labels' => $exams->map(fn ($e) => Str::limit($e->title.($e->cycle_year ? ' '.$e->cycle_year : ''), 32))->all(),
                'series' => [['label' => 'Passed', 'data' => $exams->map(fn ($e) => round($e->passed_count / max(1, $e->sat) * 100, 1))->all(), 'colour' => 1]],
                'empty' => 'No exam has been marked yet.',
            ],
        ];
    }

    /** Candidates booked into sittings on each of the next seven days. */
    private function weekAheadChart(): array
    {
        $sittings = $this->upcomingSittings();
        $booked = ExamRegistration::whereIn('exam_session_id', $sittings->pluck('id'))->where('status', '!=', 'removed')
            ->selectRaw('exam_session_id, count(*) as booked')->groupBy('exam_session_id')->pluck('booked', 'exam_session_id');

        $days = collect(range(0, 6))->map(fn (int $i) => today()->addDays($i));

        return [
            'key' => 'week-ahead', 'wide' => false,
            'title' => ucfirst(OrgType::people()).' this week',
            'subtitle' => OrgType::caption('dash_upcoming'),
            'chart' => [
                'label' => ucfirst(OrgType::people()).' booked into sittings on each of the next seven days',
                'type' => 'bar',
                'labels' => $days->map(fn ($d) => $d->isToday() ? 'Today' : $d->format('D j'))->all(),
                'series' => [['label' => ucfirst(OrgType::people()), 'data' => $days->map(fn ($d) => (int) $sittings
                    ->filter(fn ($s) => $s->starts_at->isSameDay($d))->sum(fn ($s) => $booked[$s->id] ?? 0))->all(), 'colour' => 1]],
                'empty' => 'No '.OrgType::people().' are booked for the next seven days.',
            ],
        ];
    }

    /** Questions in the bank by where they are in review: an author sees their own. */
    private function bankChart(): array
    {
        $query = Question::visibleTo($this->user);
        $counts = $query->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'key' => 'bank', 'wide' => false,
            'title' => $this->onlyWrites() ? 'My questions' : 'Question bank',
            'subtitle' => OrgType::caption('dash_review'),
            'chart' => [
                'label' => 'Questions at each stage of review',
                'type' => 'hbar',
                'labels' => array_values(Question::STATUSES),
                'series' => [['label' => 'Questions', 'data' => collect(Question::STATUSES)->keys()->map(fn ($s) => (int) ($counts[$s] ?? 0))->all(), 'colour' => 1]],
                'empty' => 'There are no questions yet.',
            ],
        ];
    }

    /** SQL for the year and month of a date column, as 2026-12, on this database. */
    public static function monthOf(string $column, string $driver): string
    {
        return match ($driver) {
            'pgsql' => "to_char({$column}, 'YYYY-MM')",
            'sqlite' => "strftime('%Y-%m', {$column})",
            default => "date_format({$column}, '%Y-%m')",
        };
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
