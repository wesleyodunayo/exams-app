<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Controller;
use App\Models\AnswerKeyCorrection;
use App\Models\Appeal;
use App\Models\Exam;
use App\Models\ExamPaperQuestion;
use App\Models\Question;
use App\Services\KeyCorrectionService;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Correct the answer key of one question for one exam: choose, preview exactly what changes, then confirm. */
class KeyCorrectionController extends Controller
{
    public function __construct(private KeyCorrectionService $corrections) {}

    public function create(Request $request, Exam $exam): View
    {
        return $this->screen($request, $exam, $request->integer('question') ?: null);
    }

    public function preview(Request $request, Exam $exam): View
    {
        $data = $request->validate([
            'question_id' => ['required', 'integer'],
            'correct' => ['required', 'array', 'min:1'],
            'correct.*' => ['integer'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['reason.min' => 'Write the reason in at least 10 characters. It goes in the audit log.', 'correct.required' => 'Choose the correct answer.']);

        $question = Question::with('options')->findOrFail($data['question_id']);

        try {
            $preview = $this->corrections->preview($exam, $question, $data['correct']);
        } catch (\DomainException $e) {
            return $this->screen($request, $exam, $question->id, null, $data['correct'], $data['reason'], $e->getMessage());
        }

        return $this->screen($request, $exam, $question->id, $preview, $data['correct'], $data['reason']);
    }

    public function apply(Request $request, Exam $exam): RedirectResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'integer'],
            'correct' => ['required', 'array', 'min:1'],
            'correct.*' => ['integer'],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
            'appeal_id' => ['nullable', 'integer'],
        ]);

        $question = Question::with('options')->findOrFail($data['question_id']);
        $appeal = ! empty($data['appeal_id']) ? Appeal::where('exam_id', $exam->id)->find($data['appeal_id']) : null;

        try {
            $done = $this->corrections->apply($exam, $question, $data['correct'], $data['reason'], $appeal, $request->user(), $request->boolean('notify'));
        } catch (\DomainException $e) {
            return redirect()->route('results.exams.keycorrection', ['exam' => $exam, 'question' => $question->id, 'appeal' => $appeal?->id])
                ->withErrors(['correct' => $e->getMessage()])->withInput();
        }

        $n = $done['summary']['changed']->count();
        $message = "Answer key corrected. {$done['summary']['attempts']} attempt(s) were marked again and {$n} result(s) changed.";

        if ($done['held_by_limit'] > 0) {
            $message .= " {$done['held_by_limit']} ".OrgType::person()."(s) were not emailed because today's bulk email limit was reached. They will see the change the next time they look at their result.";
        }

        return $appeal
            ? redirect()->route('appeals.show', $appeal)->with('status', $message)
            : redirect()->route('results.exams.show', $exam)->with('status', $message);
    }

    // ---- Helpers

    private function screen(Request $request, Exam $exam, ?int $questionId, ?array $preview = null, array $chosen = [], string $reason = '', ?string $problem = null): View
    {
        // The questions that were actually asked in this exam
        $asked = ExamPaperQuestion::whereHas('paper.session', fn ($q) => $q->where('exam_id', $exam->id))
            ->with('section')->get()->unique('question_id');

        $questions = Question::whereIn('id', $asked->pluck('question_id'))->get()->keyBy('id');
        $sections = $asked->groupBy(fn ($pq) => $pq->section?->title ?? 'Questions');

        $question = $questionId ? Question::with('options')->find($questionId) : null;
        abort_if($question && ! $asked->contains('question_id', $question->id), 404);

        return view('results.key-corrections.create', [
            'exam' => $exam,
            'questions' => $questions,
            'sections' => $sections,
            'question' => $question,
            'currentKey' => $question ? AnswerKeyCorrection::correctOptionIds($exam->id, $question->id) : [],
            'history' => $question ? AnswerKeyCorrection::where('exam_id', $exam->id)->where('question_id', $question->id)->with('correctedBy')->latest('id')->get() : collect(),
            'preview' => $preview,
            'problem' => $problem,
            'chosen' => $chosen ?: (array) old('correct', []),
            'reason' => $reason ?: (string) old('reason', ''),
            'appealId' => $request->integer('appeal') ?: $request->integer('appeal_id') ?: null,
        ]);
    }
}
