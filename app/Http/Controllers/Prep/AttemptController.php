<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Models\PrepAttempt;
use App\Models\PrepTest;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\PracticeTests;
use App\Support\QuestionImages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Taking a practice test: one question at a time, then the score with every answer explained. */
class AttemptController extends Controller
{
    public function __construct(private PracticeTests $practice) {}

    public function start(Request $request, PrepTest $test): RedirectResponse
    {
        $student = $request->user('prep');
        abort_unless($student->canTake($test), 403, 'Your access codes do not open this test.');

        $attempt = $this->practice->start($student, $test->load('topics'));

        return redirect()->route('prep.attempts.show', $attempt);
    }

    public function show(Request $request, PrepAttempt $attempt): View|RedirectResponse
    {
        $this->own($request, $attempt);

        if ($this->practice->finishIfOutOfTime($attempt)) {
            return redirect()->route('prep.attempts.result', $attempt);
        }

        $attempt->load('test', 'questions');
        $items = $attempt->questions;
        $position = (int) $request->query('q', $items->first(fn ($item) => ! $item->isAnswered())?->position ?? 1);
        $item = $items->firstWhere('position', $position) ?? $items->first();
        $item->load('question.options');

        return view('prep.attempt', ['attempt' => $attempt, 'items' => $items, 'item' => $item, 'question' => $item->question]);
    }

    public function answer(Request $request, PrepAttempt $attempt): RedirectResponse
    {
        $this->own($request, $attempt);

        if ($this->practice->finishIfOutOfTime($attempt)) {
            return redirect()->route('prep.attempts.result', $attempt)->with('status', 'Time is up. Here is how you did.');
        }

        $data = $request->validate(['position' => ['required', 'integer'], 'options' => ['array'], 'options.*' => ['integer']]);
        $item = $attempt->questions()->where('position', $data['position'])->firstOrFail();

        // In study mode the right answer is shown once a question is answered, so it cannot be changed
        if (! ($attempt->isStudy() && $item->isAnswered())) {
            $this->practice->answer($item, $data['options'] ?? []);
        }

        $next = $attempt->isStudy() ? $item->position : min($item->position + 1, $attempt->question_count);

        return redirect()->route('prep.attempts.show', [$attempt, 'q' => $next]);
    }

    public function finish(Request $request, PrepAttempt $attempt): RedirectResponse
    {
        $this->own($request, $attempt);
        $this->practice->finish($attempt);

        return redirect()->route('prep.attempts.result', $attempt);
    }

    public function result(Request $request, PrepAttempt $attempt): View|RedirectResponse
    {
        $this->own($request, $attempt);
        $this->practice->finishIfOutOfTime($attempt);

        if (! $attempt->isFinished()) {
            return redirect()->route('prep.attempts.show', $attempt);
        }

        $attempt->load('test', 'questions.question.options', 'questions.question.topic');

        return view('prep.result', ['attempt' => $attempt]);
    }

    /** A picture on a question in one of the student's own goes. */
    public function questionImage(Request $request, Question $question): StreamedResponse
    {
        $this->allowImage($request, $question->id);
        abort_unless($question->image_path, 404);

        return QuestionImages::serve($question->image_path);
    }

    public function optionImage(Request $request, QuestionOption $option): StreamedResponse
    {
        $this->allowImage($request, $option->question_id);
        abort_unless($option->image_path, 404);

        return QuestionImages::serve($option->image_path);
    }

    private function own(Request $request, PrepAttempt $attempt): void
    {
        abort_unless($attempt->prep_student_id === $request->user('prep')->id, 404);
    }

    private function allowImage(Request $request, int $questionId): void
    {
        abort_unless($request->user('prep')->attempts()->whereHas('questions', fn ($q) => $q->where('question_id', $questionId))->exists(), 403);
    }
}
