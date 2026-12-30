<?php

namespace App\Services;

use App\Models\PrepAttempt;
use App\Models\PrepAttemptQuestion;
use App\Models\PrepCode;
use App\Models\PrepStudent;
use App\Models\PrepTest;
use App\Models\Question;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Access codes, a fresh draw of questions for each go at a test, marking, and progress by topic. */
class PracticeTests
{
    /** The code as it is stored, whatever the student typed: K7QM2XPA9DRT, k7qm-2xpa-9drt and K7QM 2XPA 9DRT are one code. */
    public static function normaliseCode(string $typed): string
    {
        return implode('-', str_split(substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($typed)), 0, 12), 4));
    }

    /**
     * Gives the student the code's days of access, from today. A code works once.
     *
     * @throws ValidationException
     */
    public function redeem(PrepStudent $student, string $typed): PrepCode
    {
        return DB::transaction(function () use ($student, $typed) {
            $code = PrepCode::with('batch')->where('code', self::normaliseCode($typed))->lockForUpdate()->first();

            if (! $code || $code->withdrawn_at !== null) {
                throw ValidationException::withMessages(['code' => 'That access code is not right. Check it and try again.']);
            }
            if ($code->used_at !== null) {
                throw ValidationException::withMessages(['code' => 'That access code has already been used.']);
            }

            $code->update(['prep_student_id' => $student->id, 'used_at' => now(), 'access_ends_at' => now()->addDays($code->batch->days)]);

            return $code;
        });
    }

    /** Starts a go at the test with its own random draw, or carries on with the one not yet finished. */
    public function start(PrepStudent $student, PrepTest $test): PrepAttempt
    {
        $unfinished = $student->attempts()->where('prep_test_id', $test->id)->whereNull('finished_at')->latest('id')->first();

        if ($unfinished && ! $this->finishIfOutOfTime($unfinished)) {
            return $unfinished;
        }

        $questionIds = $test->topics->flatMap(fn ($topic) => Question::inBank('practice')->where('status', 'approved')
            ->where('topic_id', $topic->id)->inRandomOrder()->limit($topic->pivot->question_count)->pluck('id'))
            ->shuffle()->values();

        if ($questionIds->isEmpty()) {
            throw ValidationException::withMessages(['test' => 'This test has no questions yet. Try again later.']);
        }

        return DB::transaction(function () use ($student, $test, $questionIds) {
            $attempt = PrepAttempt::create([
                'prep_student_id' => $student->id,
                'prep_test_id' => $test->id,
                'mode' => $test->mode,
                'started_at' => now(),
                'deadline_at' => $test->minutes ? now()->addMinutes($test->minutes) : null,
                'question_count' => $questionIds->count(),
            ]);

            PrepAttemptQuestion::insert($questionIds->map(fn (int $id, int $index) => [
                'prep_attempt_id' => $attempt->id, 'question_id' => $id, 'position' => $index + 1,
            ])->all());

            return $attempt;
        });
    }

    /**
     * Saves the options chosen. In study mode an answer is final, since the right one is then shown.
     *
     * @param  list<int>  $optionIds
     */
    public function answer(PrepAttemptQuestion $item, array $optionIds): void
    {
        $question = $item->question()->with('options')->first();
        $chosen = collect($optionIds)->map(fn ($id) => (int) $id)->intersect($question->options->pluck('id'))->unique()->sort()->values();

        if ($chosen->isEmpty() || ($question->type !== 'multi_select' && $chosen->count() > 1)) {
            throw ValidationException::withMessages(['options' => $question->type === 'multi_select' ? 'Choose at least one answer.' : 'Choose one answer.']);
        }

        $correct = $question->options->where('is_correct', true)->pluck('id')->sort()->values();
        $item->update(['chosen' => $chosen->all(), 'is_correct' => $chosen->all() === $correct->all(), 'answered_at' => now()]);
    }

    public function finish(PrepAttempt $attempt): void
    {
        if ($attempt->isFinished()) {
            return;
        }

        $attempt->update([
            'finished_at' => $attempt->isOutOfTime() ? $attempt->deadline_at : now(),
            'correct_count' => $attempt->questions()->where('is_correct', true)->count(),
        ]);
    }

    /** Finishes a go whose time has run out. Says whether it did. */
    public function finishIfOutOfTime(PrepAttempt $attempt): bool
    {
        if (! $attempt->isFinished() && $attempt->isOutOfTime()) {
            $this->finish($attempt);

            return true;
        }

        return $attempt->isFinished();
    }

    /**
     * How the student does on each topic, over every finished go.
     *
     * @return Collection<int, object{topic: string, answered: int, correct: int}>
     */
    public function progressByTopic(PrepStudent $student): Collection
    {
        return DB::table('prep_attempt_questions')
            ->join('prep_attempts', 'prep_attempts.id', '=', 'prep_attempt_questions.prep_attempt_id')
            ->join('questions', 'questions.id', '=', 'prep_attempt_questions.question_id')
            ->join('topics', 'topics.id', '=', 'questions.topic_id')
            ->where('prep_attempts.prep_student_id', $student->id)
            ->whereNotNull('prep_attempts.finished_at')
            ->groupBy('topics.id', 'topics.name')
            ->orderBy('topics.name')
            ->selectRaw('topics.name as topic, count(*) as answered, sum(case when prep_attempt_questions.is_correct = ? then 1 else 0 end) as correct', [true])
            ->get()
            ->map(fn ($row) => (object) ['topic' => $row->topic, 'answered' => (int) $row->answered, 'correct' => (int) $row->correct]);
    }
}
