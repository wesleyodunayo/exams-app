<?php

namespace App\Http\Controllers\Results;

use App\Enums\StaffRight;
use App\Http\Controllers\Controller;
use App\Models\Appeal;
use App\Models\AttemptEvent;
use App\Models\Exam;
use App\Models\ExamRegistration;
use App\Models\Result;
use App\Services\AppealService;
use App\Services\TabAwayService;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The exam office's side of remarks: the queue, one request, and what can be done about it. */
class AppealController extends Controller
{
    public function __construct(private AppealService $appeals) {}

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), ['todo', 'decided', 'all'], true) ? $request->query('tab') : 'todo';
        $examId = $request->integer('exam') ?: null;
        $term = trim((string) $request->query('q'));

        $query = Appeal::with(['exam', 'registration'])
            ->when($tab === 'todo', fn ($q) => $q->toDo())
            ->when($tab === 'decided', fn ($q) => $q->where('status', 'decided'))
            ->when($examId, fn ($q) => $q->where('exam_id', $examId))
            ->when($term !== '', fn ($q) => $q->where('reference', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%'))
            ->orderByRaw("case status when 'open' then 0 when 'in_review' then 1 else 2 end")
            ->orderBy('submitted_at');

        return view('results.appeals.index', [
            'appeals' => $query->paginate(25)->withQueryString(),
            'tab' => $tab,
            'examId' => $examId,
            'term' => $term,
            'exams' => Exam::whereIn('id', Appeal::select('exam_id'))->orderBy('title')->get(),
            'counts' => [
                'todo' => Appeal::toDo()->count(),
                'decided' => Appeal::where('status', 'decided')->count(),
                'all' => Appeal::count(),
            ],
            'canAct' => $this->canAct($request),
        ]);
    }

    public function show(Request $request, Appeal $appeal, TabAwayService $tabAway): View
    {
        $appeal->load(['exam.sections', 'registration', 'reviewer', 'decider', 'raiser', 'corrections.question']);

        $registration = $appeal->registration;
        $result = Result::where('exam_registration_id', $registration->id)->with(['attempt', 'sections'])->latest('id')->first();
        $attempt = $result?->attempt;

        $events = $attempt ? AttemptEvent::where('attempt_id', $attempt->id)->get() : collect();
        // Each absence timed by the server, the same figures the attempt page shows
        $away = $attempt ? array_sum(array_column($tabAway->absences($attempt), 'seconds')) : 0;

        return view('results.appeals.show', [
            'appeal' => $appeal,
            'exam' => $appeal->exam,
            'registration' => $registration,
            'candidate' => $registration->candidate,
            'result' => $result,
            'attempt' => $attempt,
            'evidence' => [
                'tab_leaves' => $events->where('event_type', 'tab_hidden')->count(),
                'seconds_away' => $away,
                'timeouts' => $events->where('event_type', 'question_timed_out')->count(),
                'resumes' => $events->where('event_type', 'resumed')->count(),
                'time_given_back' => $events->whereIn('event_type', ['time_granted', 'time_granted_bulk'])->count(),
            ],
            'canAct' => $this->canAct($request),
        ]);
    }

    // ---- Logging one for a candidate

    public function create(ExamRegistration $registration): View|RedirectResponse
    {
        $result = Result::where('exam_registration_id', $registration->id)->with('exam')->latest('id')->first();

        if (! $result) {
            return back()->with('error', 'This '.OrgType::person().' has no result to check.');
        }

        if ($reason = Appeal::blockedReason($result, true)) {
            return redirect()->route('appeals.index')->with('error', $reason);
        }

        return view('results.appeals.create', ['registration' => $registration->load('exam'), 'candidate' => $registration->candidate, 'result' => $result]);
    }

    public function store(Request $request, ExamRegistration $registration): RedirectResponse
    {
        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Appeal::CATEGORIES))],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['details.min' => 'Write what the '.OrgType::person().' told you, at least a sentence.']);

        try {
            $appeal = $this->appeals->open($registration, $data['category'], $data['details'], 'office', $request->user());
        } catch (\DomainException $e) {
            return redirect()->route('appeals.index')->with('error', $e->getMessage());
        }

        return redirect()->route('appeals.show', $appeal)->with('status', "Request {$appeal->reference} logged.");
    }

    // ---- Working on one

    public function start(Request $request, Appeal $appeal): RedirectResponse
    {
        return $this->attempt($appeal, function () use ($request, $appeal) {
            $this->appeals->startReview($appeal, $request->user());

            return 'You are now checking this request. The result as it stands has been kept for comparison.';
        });
    }

    public function rescore(Request $request, Appeal $appeal): RedirectResponse
    {
        return $this->attempt($appeal, function () use ($request, $appeal) {
            $done = $this->appeals->rescore($appeal, $request->user());

            return $done['before'] == $done['after']
                ? 'The attempt was marked again from the saved answers and the result is unchanged.'
                : 'The attempt was marked again and the result changed. Ranks were updated.';
        });
    }

    public function decide(Request $request, Appeal $appeal): RedirectResponse
    {
        $data = $request->validate([
            'outcome' => ['required', 'in:'.implode(',', array_keys(Appeal::OUTCOMES))],
            'decision_note' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['decision_note.min' => 'Write a note of at least 10 characters. The '.OrgType::person().' reads it.']);

        return $this->attempt($appeal, function () use ($request, $appeal, $data) {
            $this->appeals->decide($appeal, $request->user(), $data['outcome'], $data['decision_note']);

            return 'Decision recorded. The '.OrgType::person().' can read it with their result.';
        });
    }

    // ---- Helpers

    /** Run an action and turn a refusal into a message instead of an error page. */
    private function attempt(Appeal $appeal, \Closure $do): RedirectResponse
    {
        try {
            return redirect()->route('appeals.show', $appeal)->with('status', $do());
        } catch (\DomainException $e) {
            return redirect()->route('appeals.show', $appeal)->with('error', $e->getMessage())->withInput();
        }
    }

    private function canAct(Request $request): bool
    {
        return $request->user()->hasRight(StaffRight::DecideRemarks);
    }
}
