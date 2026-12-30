<?php

namespace App\Support;

use App\Models\Exam;
use App\Models\QuestionOption;
use Illuminate\Support\Facades\DB;

/**
 * The question analytics add-on: for each question on an exam, how well it tells stronger candidates
 * from weaker ones, and how often each answer was chosen. Candidates are ranked by their whole score;
 * the top and bottom 27% are compared, the usual split for classroom item analysis.
 */
class QuestionAnalytics
{
    /** The share of candidates in each of the top and bottom groups */
    public const GROUP_SHARE = 0.27;

    /** Fewer candidates than this, and the groups are too small to compare */
    public const FEWEST_CANDIDATES = 10;

    /** A question needs this many answers in each group for its discrimination to be shown */
    public const FEWEST_IN_GROUP = 3;

    /**
     * @return array{candidates: int, grouped: bool, questions: array<int, array{
     *     discrimination: ?float,
     *     options: list<array{body: string, is_correct: bool, chosenPct: int, upperPct: ?int, lowerPct: ?int, note: ?string}>
     * }>}
     */
    public static function forExam(Exam $exam): array
    {
        $ranked = DB::table('results')
            ->join('attempts', 'attempts.id', '=', 'results.attempt_id')
            ->where('results.exam_id', $exam->id)->where('attempts.status', 'submitted')
            ->orderByDesc('results.percentage')->orderBy('results.attempt_id')
            ->pluck('results.attempt_id')->all();

        $candidates = count($ranked);
        $grouped = $candidates >= self::FEWEST_CANDIDATES;
        $groupSize = $grouped ? (int) round($candidates * self::GROUP_SHARE) : 0;
        $groupOf = $grouped
            ? array_fill_keys(array_slice($ranked, 0, $groupSize), 'upper') + array_fill_keys(array_slice($ranked, -$groupSize), 'lower')
            : [];

        /** @var array<int, array{total: int, upper: int, lower: int, upperCorrect: int, lowerCorrect: int, chosen: array<int, array{all: int, upper: int, lower: int}>}> $tally */
        $tally = [];

        $answers = DB::table('attempt_questions as aq')
            ->join('exam_paper_questions as pq', 'pq.id', '=', 'aq.exam_paper_question_id')
            ->join('results as r', 'r.attempt_id', '=', 'aq.attempt_id')
            ->join('attempts as a', 'a.id', '=', 'aq.attempt_id')
            ->where('r.exam_id', $exam->id)->where('a.status', 'submitted')
            ->select('aq.id', 'aq.attempt_id', 'aq.is_correct', 'aq.selected_option_ids', 'pq.question_id');

        foreach ($answers->lazyById(2000, 'aq.id', 'id') as $answer) {
            $question = (int) $answer->question_id;
            $group = $groupOf[$answer->attempt_id] ?? null;
            $tally[$question] ??= ['total' => 0, 'upper' => 0, 'lower' => 0, 'upperCorrect' => 0, 'lowerCorrect' => 0, 'chosen' => []];
            $tally[$question]['total']++;

            if ($group !== null) {
                $tally[$question][$group]++;
                $tally[$question][$group.'Correct'] += $answer->is_correct ? 1 : 0;
            }

            foreach (json_decode($answer->selected_option_ids ?? '[]', true) ?: [] as $optionId) {
                $tally[$question]['chosen'][(int) $optionId] ??= ['all' => 0, 'upper' => 0, 'lower' => 0];
                $tally[$question]['chosen'][(int) $optionId]['all']++;

                if ($group !== null) {
                    $tally[$question]['chosen'][(int) $optionId][$group]++;
                }
            }
        }

        $options = QuestionOption::whereIn('question_id', array_keys($tally))->orderBy('position')->orderBy('id')->get()->groupBy('question_id');
        $share = fn (int $part, int $whole): ?int => $whole > 0 ? (int) round($part / $whole * 100) : null;

        $questions = [];

        foreach ($tally as $questionId => $counts) {
            $comparable = $counts['upper'] >= self::FEWEST_IN_GROUP && $counts['lower'] >= self::FEWEST_IN_GROUP;

            $questions[$questionId] = [
                'discrimination' => $comparable
                    ? round($counts['upperCorrect'] / $counts['upper'] - $counts['lowerCorrect'] / $counts['lower'], 2)
                    : null,
                'options' => ($options[$questionId] ?? collect())->map(function (QuestionOption $option) use ($counts, $comparable, $share) {
                    $chosen = $counts['chosen'][$option->id] ?? ['all' => 0, 'upper' => 0, 'lower' => 0];
                    $upperPct = $comparable ? $share($chosen['upper'], $counts['upper']) : null;
                    $lowerPct = $comparable ? $share($chosen['lower'], $counts['lower']) : null;

                    return [
                        'body' => (string) $option->body,
                        'is_correct' => (bool) $option->is_correct,
                        'chosenPct' => $share($chosen['all'], $counts['total']) ?? 0,
                        'upperPct' => $upperPct,
                        'lowerPct' => $lowerPct,
                        'note' => match (true) {
                            $option->is_correct => null,
                            $chosen['all'] === 0 => 'Nobody chose it. Make it more believable.',
                            $comparable && $upperPct > $lowerPct => 'Stronger '.OrgType::people().' chose it more. Check it is really wrong.',
                            default => null,
                        },
                    ];
                })->values()->all(),
            ];
        }

        return ['candidates' => $candidates, 'grouped' => $grouped, 'questions' => $questions];
    }

    /** Plain words for a discrimination figure, from -1 (weaker candidates do better) to 1 */
    public static function verdict(?float $discrimination): ?string
    {
        return match (true) {
            $discrimination === null => null,
            $discrimination >= 0.3 => 'Good',
            $discrimination >= 0.2 => 'Fair',
            $discrimination >= 0 => 'Weak',
            default => 'Check the key',
        };
    }
}
