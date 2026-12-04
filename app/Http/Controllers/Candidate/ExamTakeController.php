<?php

namespace App\Http\Controllers\Candidate;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CandidateAuth;
use App\Models\Attempt;
use App\Models\AttemptQuestion;
use App\Models\QuestionOption;
use App\Services\AttemptService;
use App\Services\TabAwayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ExamTakeController extends Controller
{
    public function __construct(private AttemptService $attempts, private TabAwayService $tabAway) {}

    /**
     * Shows the section introduction or the current question. The server decides what is current.
     *
     * A normal visit gets the whole exam page. The exam page itself asks with an X-Exam-Screen
     * header and gets only the next screen as JSON, so it can swap it in without a reload.
     * Anything the exam page cannot show (the pause screen, the end, signing in) comes back
     * as { redirect } for the browser to open properly.
     */
    public function show(Request $request): View|RedirectResponse|JsonResponse
    {
        $registration = $request->attributes->get('registration');
        $attempt = $this->attempts->activeAttempt($registration);

        if (! $attempt) {
            return $this->leaveTo($request, Attempt::where('exam_registration_id', $registration->id)->where('status', 'submitted')->exists()
                ? redirect()->route('candidate.exam.finished')
                : redirect()->route('candidate.dashboard'));
        }

        if ($moved = $this->signedInElsewhere($request, $attempt)) {
            return $this->leaveTo($request, $moved);
        }

        $attempt->update(['last_seen_at' => now()]);

        if ($this->attempts->isPaused($attempt)) {
            $this->tabAway->pause($attempt); // waiting out a pause is not a gap

            return $this->wantsScreen($request)
                ? response()->json(['redirect' => route('candidate.exam.take')])
                : view('candidate.exam.paused');
        }

        $aq = $this->attempts->current($attempt);

        if (! $aq) {
            return $this->leaveTo($request, redirect()->route('candidate.exam.finished'));
        }

        $aq->load('paperQuestion.question', 'section');

        $isFirstInSection = ! AttemptQuestion::where('attempt_id', $attempt->id)
            ->where('exam_section_id', $aq->exam_section_id)->where('position', '<', $aq->position)->exists();

        // The first question of each section waits for the candidate to start the section
        if ($isFirstInSection && ! $aq->served_at) {
            return $this->screen($request, 'intro', $aq->section->title, [
                'section' => $aq->section,
                'secondsEach' => $aq->seconds_allowed,
                'count' => AttemptQuestion::where('attempt_id', $attempt->id)->where('exam_section_id', $aq->exam_section_id)->count(),
                'number' => $aq->position,
                'total' => $attempt->questions()->count(),
            ]);
        }

        if (! $aq->served_at) {
            $this->attempts->serve($aq);
            $aq->refresh();
        }

        $question = $aq->paperQuestion->question;
        $options = QuestionOption::whereIn('id', $aq->option_order)->get()->keyBy('id');

        return $this->screen($request, 'question', 'Question '.$aq->position, [
            'aq' => $aq,
            'question' => $question,
            'options' => collect($aq->option_order)->map(fn ($id) => $options[$id] ?? null)->filter()->values(),
            'selected' => array_map('intval', $aq->selected_option_ids ?? []),
            'section' => $aq->section,
            'number' => $aq->position,
            'total' => $attempt->questions()->count(),
            'isLast' => $aq->position === $attempt->questions()->count(),
            'remainingMs' => $this->attempts->remainingMs($aq),
            'multi' => $question->type === 'multi_select',
        ]);
    }

    /** The candidate starts a section: the clock on its first question starts now. */
    public function beginSection(Request $request): View|RedirectResponse|JsonResponse
    {
        $attempt = $this->attempts->activeAttempt($request->attributes->get('registration'));

        if ($attempt && ($moved = $this->signedInElsewhere($request, $attempt))) {
            return $this->leaveTo($request, $moved);
        }

        if ($attempt && ! $this->attempts->isPaused($attempt)) {
            $aq = $this->attempts->current($attempt);
            if ($aq && ! $aq->served_at) {
                $this->attempts->serve($aq);
            }
        }

        return $this->afterAction($request);
    }

    /** Autosave. Called every time the candidate changes their selection. */
    public function answer(Request $request): JsonResponse
    {
        $attempt = $this->attempts->activeAttempt($request->attributes->get('registration'));

        if (! $attempt || ! $this->attempts->tokenMatches($attempt, $request->session()->get('attempt_token'))) {
            return response()->json(['reload' => true], 409);
        }

        $data = $request->validate([
            'question' => ['required', 'integer'],
            'selected' => ['nullable', 'array', 'max:6'],
            'selected.*' => ['integer'],
        ]);

        // Paused: nothing is saved or closed, and the page shows the waiting screen
        if ($this->attempts->isPaused($attempt)) {
            return response()->json(['reload' => true, 'paused' => true], 409);
        }

        $aq = $attempt->questions()->where('status', 'pending')->first();

        // Wrong question, or the time ran out: the page needs to reload so the server can move on
        if (! $aq || $aq->id !== (int) $data['question'] || ! $this->attempts->isOpenForAnswer($aq)) {
            return response()->json(['reload' => true], 409);
        }

        $aq->update($this->selection($aq, $data['selected'] ?? []));

        return response()->json(['saved' => true, 'remaining_ms' => $this->attempts->remainingMs($aq)]);
    }

    /** Lock the current question and move on. The final selection is sent along as a fallback for a failed autosave. */
    public function next(Request $request): View|RedirectResponse|JsonResponse
    {
        $attempt = $this->attempts->activeAttempt($request->attributes->get('registration'));

        if (! $attempt) {
            return $this->afterAction($request);
        }
        if ($moved = $this->signedInElsewhere($request, $attempt)) {
            return $this->leaveTo($request, $moved);
        }

        // Paused: the question stays open and the waiting screen is shown
        if ($this->attempts->isPaused($attempt)) {
            return $this->afterAction($request);
        }

        $aq = $attempt->questions()->where('status', 'pending')->first();

        if ($aq && $aq->id === (int) $request->input('question')) {
            if ($this->attempts->isOpenForAnswer($aq)) {
                $aq->update($this->selection($aq, (array) $request->input('selected', [])));
                $this->attempts->close($aq, 'manual');
            } else {
                $this->attempts->close($aq, 'timeout');
            }
        }

        return $this->afterAction($request);
    }

    /**
     * Integrity events from the browser, for example the candidate leaving the tab.
     * The browser only says what happened; how long an absence lasted is measured here.
     */
    public function event(Request $request): JsonResponse
    {
        $attempt = $this->attempts->activeAttempt($request->attributes->get('registration'));
        $type = $request->input('type');
        $away = null;

        if ($attempt) {
            match ($type) {
                'tab_hidden' => $this->tabAway->hidden($attempt, $request),
                // The heartbeat may have closed the absence a moment earlier; the page still gets the figure
                'tab_visible' => $away = $this->tabAway->visible($attempt, $request) ?? $this->tabAway->recentReturn($attempt),
                'fullscreen_exit', 'window_blur', 'window_focus' => $this->attempts->event($attempt, $type, $request),
                default => null,
            };
        }

        return response()->json(['ok' => true, 'away_seconds' => $away]);
    }

    /**
     * The exam page asks every few seconds whether the invigilator has paused (or resumed) the sitting.
     * The same call is the heartbeat: it says whether the page can be seen.
     */
    public function state(Request $request): JsonResponse
    {
        $registration = $request->attributes->get('registration');

        if ($request->has('visible') && ($attempt = $this->attempts->activeAttempt($registration))) {
            $this->tabAway->heartbeat($attempt, $request->boolean('visible'), $request);
        }

        return response()->json(['paused' => (bool) $registration->examSession?->paused_at]);
    }

    public function finished(Request $request): View|RedirectResponse
    {
        $registration = $request->attributes->get('registration');

        if (! Attempt::where('exam_registration_id', $registration->id)->where('status', 'submitted')->exists()) {
            return redirect()->route('candidate.dashboard');
        }

        return view('candidate.exam.finished', ['registration' => $registration->load('exam')]);
    }

    // ---- Helpers ----

    /** The exam page is asking for the next screen only, to swap in without a reload. */
    private function wantsScreen(Request $request): bool
    {
        return $request->header('X-Exam-Screen') === '1';
    }

    /**
     * One screen of the exam: the whole page for a normal visit, or just the screen for the exam page.
     *
     * @param  'intro'|'question'  $screen
     * @param  array<string, mixed>  $data
     */
    private function screen(Request $request, string $screen, string $title, array $data): View|JsonResponse
    {
        if ($this->wantsScreen($request)) {
            return response()->json([
                'screen' => $screen,
                'title' => $title,
                'html' => view('candidate.exam.partials.'.$screen, $data)->render(),
            ]);
        }

        return view('candidate.exam.question', ['screen' => $screen, 'title' => $title, 'data' => $data]);
    }

    /** Somewhere the exam page cannot show itself. A message flashed on the redirect is kept for that page. */
    private function leaveTo(Request $request, RedirectResponse $redirect): RedirectResponse|JsonResponse
    {
        return $this->wantsScreen($request) ? response()->json(['redirect' => $redirect->getTargetUrl()]) : $redirect;
    }

    /** After an action, the exam page gets the screen that follows straight away; a normal form goes back to the page. */
    private function afterAction(Request $request): View|RedirectResponse|JsonResponse
    {
        return $this->wantsScreen($request) ? $this->show($request) : redirect()->route('candidate.exam.take');
    }

    /** Keep only options that belong to this question, and only one for single-answer questions. */
    private function selection(AttemptQuestion $aq, array $ids): array
    {
        $allowed = collect($aq->option_order)->map(fn ($id) => (int) $id);
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()->filter(fn ($id) => $allowed->contains($id))->values();

        $aq->loadMissing('paperQuestion.question');
        if ($aq->paperQuestion->question->type !== 'multi_select') {
            $ids = $ids->take(1);
        }

        return ['selected_option_ids' => $ids->all(), 'answered_at' => $ids->isEmpty() ? null : now()];
    }

    /** If the candidate signed in again somewhere else, this older session is switched off. */
    private function signedInElsewhere(Request $request, Attempt $attempt): ?RedirectResponse
    {
        if ($this->attempts->tokenMatches($attempt, $request->session()->get('attempt_token'))) {
            return null;
        }

        $request->session()->forget(CandidateAuth::SESSION_KEY);

        return redirect()->route('candidate.login')
            ->withErrors(['exam_number' => 'You signed in on another computer, so this one has been signed out.']);
    }
}
