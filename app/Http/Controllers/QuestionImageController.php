<?php

namespace App\Http\Controllers;

use App\Enums\StaffRight;
use App\Models\AttemptQuestion;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Services\AttemptService;
use App\Support\QuestionImages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pictures on questions and answer options. Staff see them where they may see the question;
 * a candidate sees them only for a question of their own exam that has been put in front of them.
 */
class QuestionImageController extends Controller
{
    public function __construct(private AttemptService $attempts) {}

    public function staffQuestion(Request $request, Question $question): StreamedResponse
    {
        $this->allowStaff($request, $question);
        abort_unless($question->image_path, 404);

        return QuestionImages::serve($question->image_path);
    }

    public function staffOption(Request $request, QuestionOption $option): StreamedResponse
    {
        $this->allowStaff($request, $option->question()->withTrashed()->firstOrFail());
        abort_unless($option->image_path, 404);

        return QuestionImages::serve($option->image_path);
    }

    public function candidateQuestion(Request $request, Question $question): StreamedResponse
    {
        $this->allowCandidate($request, $question->id);
        abort_unless($question->image_path, 404);

        return QuestionImages::serve($question->image_path);
    }

    public function candidateOption(Request $request, QuestionOption $option): StreamedResponse
    {
        $this->allowCandidate($request, $option->question_id);
        abort_unless($option->image_path, 404);

        return QuestionImages::serve($option->image_path);
    }

    /** The question bank's own readers, and those who set papers, mark results and decide remarks. */
    private function allowStaff(Request $request, Question $question): void
    {
        $user = $request->user();

        abort_unless(
            Gate::forUser($user)->allows('view', $question)
                || $user->hasAnyRight(StaffRight::ManageExams, StaffRight::ViewResults),
            403,
        );
    }

    /** Only a question in the candidate's exam now running, once it has been shown to them. */
    private function allowCandidate(Request $request, int $questionId): void
    {
        $attempt = $this->attempts->activeAttempt($request->attributes->get('registration'));

        abort_unless($attempt, 403);

        $shown = AttemptQuestion::where('attempt_id', $attempt->id)
            ->whereHas('paperQuestion', fn ($q) => $q->where('question_id', $questionId))
            ->when(! $attempt->deadline_at, fn ($q) => $q->whereNotNull('served_at'))
            ->exists();

        abort_unless($shown, 403);
    }
}
