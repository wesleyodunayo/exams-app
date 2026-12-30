<?php

namespace App\Support;

use App\Models\Exam;
use App\Models\ExamSection;
use App\Models\Result;
use Illuminate\Support\Collection;

/**
 * The charts on an exam's results and question analysis pages, in the shape x-chart takes.
 * They always cover the whole exam, whatever the results list is filtered to.
 */
class ResultCharts
{
    /** Below this share correct a question is very hard; above VERY_EASY it is very easy. */
    public const VERY_HARD = 30;

    public const VERY_EASY = 95;

    /** A question candidates often run out of time on: timed out this share of the time or more. */
    public const OFTEN_TIMED_OUT = 20;

    /**
     * Marked candidates in bands of ten, split into passed and failed.
     *
     * @param  Collection<int, array{result: Result}>  $rows
     */
    public static function scoresChart(Collection $rows): array
    {
        $passed = array_fill(0, 10, 0);
        $failed = array_fill(0, 10, 0);

        foreach ($rows as $row) {
            $band = min(9, max(0, intdiv((int) floor((float) $row['result']->percentage), 10)));
            $row['result']->passed ? $passed[$band]++ : $failed[$band]++;
        }

        return [
            'label' => ucfirst(OrgType::people()).' by score, in bands of ten, passed and failed',
            'type' => 'bar', 'stacked' => true,
            'labels' => array_map(fn (int $i) => $i === 9 ? '90–100' : ($i * 10).'–'.($i * 10 + 9), range(0, 9)),
            'series' => [
                ['label' => 'Passed', 'data' => $passed, 'colour' => 1],
                ['label' => 'Failed', 'data' => $failed, 'colour' => 2],
            ],
            'empty' => 'No one has been marked yet.',
        ];
    }

    /**
     * Registered candidates by where they are: finished, writing, not started or absent.
     *
     * @param  Collection<string, int>  $counts  registrations for each status
     */
    public static function candidatesChart(Collection $counts): array
    {
        $parts = [
            'Finished' => (int) ($counts['completed'] ?? 0),
            'Writing' => (int) ($counts['in_progress'] ?? 0),
            'Not started' => (int) ($counts['assigned'] ?? 0) + (int) ($counts['checked_in'] ?? 0) + (int) ($counts['admitted'] ?? 0),
            'Absent' => (int) ($counts['absent'] ?? 0),
        ];

        return [
            'label' => 'Registered '.OrgType::people().' by where they are',
            'type' => 'doughnut', 'centre' => 'Registered',
            'labels' => array_keys($parts),
            'series' => [['label' => ucfirst(OrgType::people()), 'data' => array_values($parts), 'colour' => [1, 2, 3, 4]]],
            'empty' => 'No one is registered for this exam.',
        ];
    }

    /**
     * The average score in each section, as a share of the section's marks.
     *
     * @param  Collection<int, array{result: Result}>  $rows
     */
    public static function sectionsChart(Exam $exam, Collection $rows): array
    {
        $sectionResults = $rows->flatMap(fn ($row) => $row['result']->sections);

        $averages = $exam->sections->map(function ($section) use ($sectionResults) {
            $mine = $sectionResults->where('exam_section_id', $section->id);
            $max = (float) $mine->sum('max_marks');

            return $max > 0 ? round((float) $mine->sum('marks') / $max * 100, 1) : 0;
        });

        return [
            'label' => 'Average score in each section, as a percentage',
            'type' => 'bar', 'unit' => '%', 'max' => 100,
            'labels' => $exam->sections->pluck('title')->all(),
            'series' => [['label' => 'Average score', 'data' => $rows->isEmpty() ? [] : $averages->all(), 'colour' => 1]],
            'empty' => 'No one has been marked yet.',
        ];
    }

    /**
     * The average score in each sitting. A large gap can mean one paper was harder.
     *
     * @param  array<int, array{name: string, count: int, average: float}>  $sittings
     */
    public static function sittingsChart(array $sittings): array
    {
        return [
            'label' => 'Average score in each sitting, as a percentage',
            'type' => 'hbar', 'unit' => '%', 'max' => 100,
            'height' => max(140, 48 * count($sittings) + 60),
            'labels' => array_map(fn ($s) => $s['name'].' ('.$s['count'].')', $sittings),
            'series' => [['label' => 'Average score', 'data' => array_column($sittings, 'average'), 'colour' => 1]],
            'empty' => 'No one has been marked yet.',
        ];
    }

    /**
     * The counts above the question analysis: questions asked, and those that need a look.
     *
     * @param  Collection<int, array{correctPct: int, timedOutPct: int}>  $rows
     * @return array{questions: int, hard: int, easy: int, timed_out: int}
     */
    public static function analysisFigures(Collection $rows): array
    {
        return [
            'questions' => $rows->count(),
            'hard' => $rows->filter(fn ($r) => $r['correctPct'] < self::VERY_HARD)->count(),
            'easy' => $rows->filter(fn ($r) => $r['correctPct'] > self::VERY_EASY)->count(),
            'timed_out' => $rows->filter(fn ($r) => $r['timedOutPct'] >= self::OFTEN_TIMED_OUT)->count(),
        ];
    }

    /**
     * Questions by how many candidates got them right, from very hard to very easy.
     *
     * @param  Collection<int, array{correctPct: int}>  $rows
     */
    public static function difficultyChart(Collection $rows): array
    {
        $bands = ['Under 30%' => 0, '30–49%' => 0, '50–69%' => 0, '70–95%' => 0, 'Over 95%' => 0];

        foreach ($rows as $row) {
            $pct = $row['correctPct'];
            $band = match (true) {
                $pct < self::VERY_HARD => 'Under 30%',
                $pct < 50 => '30–49%',
                $pct < 70 => '50–69%',
                $pct <= self::VERY_EASY => '70–95%',
                default => 'Over 95%',
            };
            $bands[$band]++;
        }

        return [
            'label' => 'Questions by the share of '.OrgType::people().' who got them right',
            'type' => 'bar',
            'labels' => array_keys($bands),
            'series' => [['label' => 'Questions', 'data' => $rows->isEmpty() ? [] : array_values($bands), 'colour' => 1]],
            'empty' => 'No submitted attempts yet.',
        ];
    }

    /**
     * Answers in each section: right, wrong or left blank, as a share of the answers.
     *
     * @param  Collection<int, array{section: ?ExamSection, total: int, correct: int, unanswered: int}>  $rows
     */
    public static function answersChart(Exam $exam, Collection $rows): array
    {
        $share = fn (int $part, int $total) => $total > 0 ? round($part / $total * 100, 1) : 0;
        $right = $wrong = $blank = [];

        foreach ($exam->sections as $section) {
            $mine = $rows->filter(fn ($r) => $r['section']?->id === $section->id);
            $total = (int) $mine->sum('total');
            $correct = (int) $mine->sum('correct');
            $unanswered = (int) $mine->sum('unanswered');

            $right[] = $share($correct, $total);
            $wrong[] = $share($total - $correct - $unanswered, $total);
            $blank[] = $share($unanswered, $total);
        }

        return [
            'label' => 'Answers in each section: right, wrong or left blank, as a percentage',
            'type' => 'bar', 'stacked' => true, 'unit' => '%', 'max' => 100,
            'labels' => $exam->sections->pluck('title')->all(),
            'series' => $rows->isEmpty() ? [] : [
                ['label' => 'Right', 'data' => $right, 'colour' => 1],
                ['label' => 'Wrong', 'data' => $wrong, 'colour' => 2],
                ['label' => 'Left blank', 'data' => $blank, 'colour' => 'muted'],
            ],
            'empty' => 'No submitted attempts yet.',
        ];
    }
}
