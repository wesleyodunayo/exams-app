<?php

namespace App\Support;

use App\Models\Appeal;
use App\Models\Attempt;
use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The figures and charts on the dashboard for one period (and, if chosen, one exam), each figure
 * compared with the period just before it of the same length.
 */
class ExamAnalytics
{
    /** @var array<string, string> */
    public const PERIODS = ['today' => 'Today', '7d' => 'Last 7 days', '30d' => 'Last 30 days', '90d' => 'Last 90 days', 'year' => 'Last 12 months'];

    public const DEFAULT_PERIOD = '30d';

    /** Where a registration is on the day, in the order it gets there. "removed" is left out everywhere. */
    public const REGISTRATION_STATUSES = [
        'assigned' => 'Not arrived', 'checked_in' => 'Checked in', 'admitted' => 'Admitted',
        'in_progress' => 'Writing', 'completed' => 'Finished', 'absent' => 'Absent',
    ];

    /** Most exams a chart shows by name; the rest are put together as "Other". */
    public const MOST_EXAMS = 5;

    /** @var array<string, array<string, int|float|null>> */
    private array $counted = [];

    public function __construct(public readonly string $period = self::DEFAULT_PERIOD, public readonly ?int $examId = null)
    {
        if (! array_key_exists($period, self::PERIODS)) {
            throw new \InvalidArgumentException("Unknown period [{$period}].");
        }
    }

    /** The period and exam chosen on the dashboard, ignoring anything it does not know. */
    public static function fromRequest(Request $request): self
    {
        $period = (string) $request->query('period', self::DEFAULT_PERIOD);
        $examId = (int) $request->query('exam');

        return new self(
            array_key_exists($period, self::PERIODS) ? $period : self::DEFAULT_PERIOD,
            $examId > 0 && Exam::whereKey($examId)->exists() ? $examId : null,
        );
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} from and to, inclusive */
    public function range(): array
    {
        $now = CarbonImmutable::now();

        return [match ($this->period) {
            'today' => $now->startOfDay(),
            '7d' => $now->subDays(6)->startOfDay(),
            '30d' => $now->subDays(29)->startOfDay(),
            '90d' => $now->subDays(89)->startOfDay(),
            'year' => $now->subMonthsNoOverflow(12)->startOfDay(),
        }, $now];
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the same length of time just before */
    public function previousRange(): array
    {
        [$from, $to] = $this->range();

        return [$from->subSeconds((int) $from->diffInSeconds($to, true) + 1), $from->subSecond()];
    }

    public function periodLabel(): string
    {
        return self::PERIODS[$this->period];
    }

    /**
     * The figures across the top. $change is against the period before (percent for counts, points
     * for rates), null when there is nothing to compare with; $better says which way is good news.
     *
     * @return list<array{key: string, label: string, value: string, change: ?float, unit: string, better: 'up'|'down'|null}>
     */
    public function figures(): array
    {
        $now = $this->counts(...$this->range());
        $before = $this->counts(...$this->previousRange());

        $count = fn (string $key, string $label, ?string $better) => [
            'key' => $key, 'label' => $label, 'value' => number_format((int) $now[$key]), 'unit' => '%', 'better' => $better,
            'change' => $before[$key] > 0 ? round(($now[$key] - $before[$key]) / $before[$key] * 100, 1) : null,
        ];
        $rate = fn (string $key, string $label) => [
            'key' => $key, 'label' => $label, 'value' => $now[$key] === null ? '–' : rtrim(rtrim(number_format($now[$key], 1), '0'), '.').'%',
            'unit' => 'pts', 'better' => 'up',
            'change' => $now[$key] !== null && $before[$key] !== null ? round($now[$key] - $before[$key], 1) : null,
        ];

        return [
            $count('booked', ucfirst(OrgType::people()).' booked', null),
            $count('sat', 'Exams taken', 'up'),
            $count('passed', 'Passed', 'up'),
            $count('failed', 'Failed', 'down'),
            $rate('pass_rate', 'Pass rate'),
            $rate('average', 'Average score'),
            $count('absent', 'Absent', 'down'),
            $count('remarks', 'Remark requests', 'down'),
        ];
    }

    /** Booked to passed: how many got through each step of exam day. */
    public function progressChart(): array
    {
        $c = $this->counts(...$this->range());

        return [
            'label' => ucfirst(OrgType::people()).' at each step of exam day, '.Str::lower($this->periodLabel()),
            'type' => 'bar',
            'labels' => ['Booked', 'Checked in', 'Started', 'Handed in', 'Marked', 'Passed'],
            'series' => [['label' => ucfirst(OrgType::people()), 'data' => [$c['booked'], $c['checked_in'], $c['sat'], $c['submitted'], $c['marked'], $c['passed']], 'colour' => [1, 2, 3, 4, 5, 6]]],
            'empty' => 'No one was booked into a sitting in this period.',
        ];
    }

    /** Where each booked candidate is now: not arrived, checked in, writing, finished or absent. */
    public function statusChart(): array
    {
        [$from, $to] = $this->range();
        $counts = $this->registrations($from, $to)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'label' => 'Booked '.OrgType::people().' by where they are now, '.Str::lower($this->periodLabel()),
            'type' => 'doughnut', 'centre' => 'Booked',
            'labels' => array_values(self::REGISTRATION_STATUSES),
            'series' => [['label' => ucfirst(OrgType::people()), 'data' => collect(self::REGISTRATION_STATUSES)->keys()->map(fn ($s) => (int) ($counts[$s] ?? 0))->all(), 'colour' => [1, 2, 3, 4, 5, 6]]],
            'empty' => 'No one was booked into a sitting in this period.',
        ];
    }

    /** Exams taken in the period for each exam, the busiest first, the rest as "Other". */
    public function byExamChart(): array
    {
        [$from, $to] = $this->range();
        $rows = $this->attempts($from, $to)
            ->join('exams', 'exams.id', '=', 'r.exam_id')
            ->selectRaw('exams.title, exams.cycle_year, count(*) as total')
            ->groupBy('r.exam_id', 'exams.title', 'exams.cycle_year')
            ->orderByDesc('total')
            ->get();

        $shown = $rows->take(self::MOST_EXAMS);
        $other = (int) $rows->slice(self::MOST_EXAMS)->sum('total');
        $labels = $shown->map(fn ($e) => $e->title.($e->cycle_year ? ' '.$e->cycle_year : ''))->all();
        $data = $shown->map(fn ($e) => (int) $e->total)->all();
        $colours = range(1, max(1, $shown->count()));

        if ($other > 0) {
            $labels[] = 'Other';
            $data[] = $other;
            $colours[] = 'muted';
        }

        return [
            'label' => 'Exams taken for each exam, '.Str::lower($this->periodLabel()),
            'type' => 'bar', 'slant' => true,
            'labels' => $labels,
            'series' => [['label' => 'Exams taken', 'data' => $data, 'colour' => $colours]],
            'empty' => 'No one took an exam in this period.',
        ];
    }

    /** How the marks spread out: candidates in each band of ten. */
    public function scoresChart(): array
    {
        [$from, $to] = $this->range();
        $scores = $this->attempts($from, $to)->join('results', 'results.attempt_id', '=', 'attempts.id')->pluck('results.percentage');
        $bands = array_fill(0, 10, 0);
        foreach ($scores as $score) {
            $bands[min(9, intdiv((int) floor((float) $score), 10))]++;
        }

        return [
            'label' => ucfirst(OrgType::people()).' by score, in bands of ten, '.Str::lower($this->periodLabel()),
            'type' => 'bar',
            'labels' => array_map(fn (int $i) => $i === 9 ? '90–100' : ($i * 10).'–'.($i * 10 + 9), range(0, 9)),
            'series' => [['label' => ucfirst(OrgType::people()), 'data' => $bands, 'colour' => 1]],
            'empty' => 'No one has been marked in this period.',
        ];
    }

    /** The exams to choose from: those that have had candidates, newest first. */
    public static function examChoices(): Collection
    {
        return Exam::whereIn('id', ExamRegistration::select('exam_id'))->orderByDesc('cycle_year')->orderBy('title')->get(['id', 'title', 'cycle_year']);
    }

    /** @return array<string, int|float|null> */
    private function counts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->counted[$from->toIso8601String()] ??= (function () use ($from, $to) {
            $registrations = $this->registrations($from, $to);
            $attempts = $this->attempts($from, $to)
                ->leftJoin('results', 'results.attempt_id', '=', 'attempts.id')
                ->selectRaw('count(*) as sat')
                ->selectRaw("sum(case when attempts.status = 'submitted' then 1 else 0 end) as submitted")
                ->selectRaw('count(results.id) as marked')
                ->selectRaw('sum(case when results.id is not null and results.passed then 1 else 0 end) as passed_count')
                ->selectRaw('avg(results.percentage) as average_score')
                ->toBase()
                ->first();

            $marked = (int) $attempts->marked;
            $passed = (int) $attempts->passed_count;

            return [
                'booked' => (clone $registrations)->count(),
                'checked_in' => (clone $registrations)->whereNotIn('status', ['assigned', 'absent'])->count(),
                'absent' => (clone $registrations)->where('status', 'absent')->count(),
                'sat' => (int) $attempts->sat,
                'submitted' => (int) $attempts->submitted,
                'marked' => $marked,
                'passed' => $passed,
                'failed' => $marked - $passed,
                'pass_rate' => $marked > 0 ? $passed / $marked * 100 : null,
                'average' => $attempts->average_score !== null ? (float) $attempts->average_score : null,
                'remarks' => Appeal::whereBetween('created_at', [$from, $to])->when($this->examId, fn ($q) => $q->where('exam_id', $this->examId))->count(),
            ];
        })();
    }

    /** Candidates booked into sittings that start in the period. */
    private function registrations(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return ExamRegistration::query()
            ->where('status', '!=', 'removed')
            ->whereIn('exam_session_id', ExamSession::whereBetween('starts_at', [$from, $to])->select('id'))
            ->when($this->examId, fn ($q) => $q->where('exam_id', $this->examId));
    }

    /** Exams started in the period (cancelled attempts left out), joined to their registration as "r". */
    private function attempts(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Attempt::query()
            ->join('exam_registrations as r', 'r.id', '=', 'attempts.exam_registration_id')
            ->where('attempts.status', '!=', 'void')
            ->whereBetween('attempts.started_at', [$from, $to])
            ->when($this->examId, fn ($q) => $q->where('r.exam_id', $this->examId));
    }
}
