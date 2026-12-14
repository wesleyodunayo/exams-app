<?php

namespace App\Http\Controllers;

use App\Support\ExamScreenUrls;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\View\View;

/**
 * A short practice exam on the real exam page: the same section start, timer, full screen and
 * tab-away warning, with a few everyday questions. Open to anyone, with no sign-in.
 *
 * Nothing is written to the database. The whole run lives in the visitor's session, and the
 * page talks only to these routes, so practice can never touch a real attempt or result.
 */
class PracticeController extends Controller
{
    private const SESSION_KEY = 'practice';

    public const SECONDS_PER_QUESTION = 40;

    /** Late answers within this many seconds of the deadline still count (network lag), as in the real exam. */
    private const GRACE_SECONDS = 2;

    /**
     * Everyday questions, so the practice is about using the screen, not about knowledge.
     * Never taken from the question bank, which must stay secret.
     *
     * @var list<array{stem: string, type: string, options: list<string>, correct: list<int>}>
     */
    public const QUESTIONS = [
        ['stem' => 'What is 7 + 5?', 'type' => 'single_choice', 'options' => ['10', '12', '13', '15'], 'correct' => [2]],
        ['stem' => 'Lagos is a city in Nigeria.', 'type' => 'true_false', 'options' => ['True', 'False'], 'correct' => [1]],
        ['stem' => 'Which of these are colours?', 'type' => 'multi_select', 'options' => ['Red', 'Table', 'Blue', 'Green'], 'correct' => [1, 3, 4]],
        ['stem' => 'Which month comes after March?', 'type' => 'single_choice', 'options' => ['February', 'April', 'May', 'June'], 'correct' => [2]],
        ['stem' => 'How many minutes are in one hour?', 'type' => 'single_choice', 'options' => ['30', '60', '90', '100'], 'correct' => [2]],
    ];

    public function index(): View
    {
        return view('practice.index', ['count' => count(self::QUESTIONS), 'seconds' => self::SECONDS_PER_QUESTION]);
    }

    public function start(Request $request): RedirectResponse
    {
        $request->session()->put(self::SESSION_KEY, [
            'position' => 1, 'served_at' => null, 'answers' => [],
            'hidden_at' => null, 'away' => [], 'fullscreen_exits' => 0,
        ]);

        return redirect()->route('practice.take');
    }

    /** The section start or the current question, decided here, exactly as the real exam does. */
    public function take(Request $request): View|RedirectResponse|JsonResponse
    {
        $run = $this->run($request);

        if ($run === null) {
            return $this->leaveTo($request, route('practice.index'));
        }

        $run = $this->closeIfTimedOut($run);

        if ($run['position'] > count(self::QUESTIONS)) {
            $this->save($request, $run);

            return $this->leaveTo($request, route('practice.finished'));
        }

        // The first question waits for "Begin section"; after that each question starts as it is shown
        if ($run['served_at'] === null && $run['position'] === 1) {
            $this->save($request, $run);

            return $this->screen($request, 'intro', 'Practice section', [
                'section' => $this->section(),
                'secondsEach' => self::SECONDS_PER_QUESTION,
                'count' => count(self::QUESTIONS),
                'number' => 1,
                'total' => count(self::QUESTIONS),
            ]);
        }

        if ($run['served_at'] === null) {
            $run['served_at'] = self::now();
        }
        $this->save($request, $run);

        $position = $run['position'];
        $data = self::QUESTIONS[$position - 1];

        return $this->screen($request, 'question', 'Question '.$position, [
            'aq' => new Fluent(['id' => $position, 'seconds_allowed' => self::SECONDS_PER_QUESTION]),
            'question' => new Fluent(['stem' => $data['stem'], 'type' => $data['type']]),
            'options' => $this->options($data),
            'selected' => $run['answers'][$position] ?? [],
            'section' => $this->section(),
            'number' => $position,
            'total' => count(self::QUESTIONS),
            'isLast' => $position === count(self::QUESTIONS),
            'remainingMs' => $this->remainingMs($run),
            'multi' => $data['type'] === 'multi_select',
        ]);
    }

    public function begin(Request $request): View|RedirectResponse|JsonResponse
    {
        $run = $this->run($request);

        if ($run !== null && $run['position'] === 1 && $run['served_at'] === null) {
            $run['served_at'] = self::now();
            $this->save($request, $run);
        }

        return $this->afterAction($request);
    }

    /** Autosave, as the real exam does on every change. */
    public function answer(Request $request): JsonResponse
    {
        $run = $this->run($request);
        $data = $request->validate([
            'question' => ['required', 'integer'],
            'selected' => ['nullable', 'array', 'max:6'],
            'selected.*' => ['integer'],
        ]);

        if ($run === null || $run['served_at'] === null || $run['position'] !== (int) $data['question'] || ! $this->isOpen($run)) {
            return response()->json(['reload' => true], 409);
        }

        $run['answers'][$run['position']] = $this->selection($run['position'], $data['selected'] ?? []);
        $this->save($request, $run);

        return response()->json(['saved' => true, 'remaining_ms' => $this->remainingMs($run)]);
    }

    /** Lock the current question and move on. */
    public function next(Request $request): View|RedirectResponse|JsonResponse
    {
        $run = $this->run($request);

        if ($run !== null && $run['served_at'] !== null && $run['position'] === (int) $request->input('question')) {
            if ($this->isOpen($run)) {
                $run['answers'][$run['position']] = $this->selection($run['position'], (array) $request->input('selected', []));
            }
            $run['position']++;
            $run['served_at'] = null;
            $this->save($request, $run);
        }

        return $this->afterAction($request);
    }

    /** Leaving the tab is timed and shown, as in the real exam, but only kept for the summary at the end. */
    public function event(Request $request): JsonResponse
    {
        $run = $this->run($request);
        $away = null;

        if ($run !== null) {
            $type = $request->input('type');

            if ($type === 'tab_hidden') {
                $run['hidden_at'] ??= self::now();
            } elseif ($type === 'tab_visible' && $run['hidden_at'] !== null) {
                $away = max(1, (int) round(self::now() - $run['hidden_at']));
                $run['away'][] = $away;
                $run['hidden_at'] = null;
            } elseif ($type === 'fullscreen_exit') {
                $run['fullscreen_exits']++;
            }

            $this->save($request, $run);
        }

        return response()->json(['ok' => true, 'away_seconds' => $away]);
    }

    /** The page's heartbeat. A practice is never paused by an invigilator. */
    public function state(): JsonResponse
    {
        return response()->json(['paused' => false]);
    }

    /** What the candidate chose, the right answers, and how often they left the page. */
    public function finished(Request $request): View|RedirectResponse
    {
        $run = $this->run($request);

        if ($run === null || $run['position'] <= count(self::QUESTIONS)) {
            return redirect()->route('practice.index');
        }

        $rows = collect(self::QUESTIONS)->map(function (array $q, int $i) use ($run) {
            $chosen = $run['answers'][$i + 1] ?? [];
            $sorted = $chosen;
            sort($sorted);

            return [
                'number' => $i + 1,
                'stem' => $q['stem'],
                'chosen' => collect($chosen)->map(fn ($id) => $q['options'][$id - 1] ?? null)->filter()->implode(', '),
                'correct' => collect($q['correct'])->map(fn ($id) => $q['options'][$id - 1])->implode(', '),
                'right' => $sorted === $q['correct'],
            ];
        });

        return view('practice.finished', [
            'rows' => $rows,
            'score' => $rows->where('right', true)->count(),
            'awayCount' => count($run['away']),
            'awaySeconds' => array_sum($run['away']),
            'fullscreenExits' => $run['fullscreen_exits'],
        ]);
    }

    // ---- Helpers ----

    /** Seconds, to the microsecond, from the app's clock (so tests can move it). */
    private static function now(): float
    {
        return now()->getPreciseTimestamp(6) / 1_000_000;
    }

    /** @return array{position: int, served_at: ?float, answers: array<int, list<int>>, hidden_at: ?float, away: list<int>, fullscreen_exits: int}|null */
    private function run(Request $request): ?array
    {
        return $request->session()->get(self::SESSION_KEY);
    }

    private function save(Request $request, array $run): void
    {
        $request->session()->put(self::SESSION_KEY, $run);
    }

    private function remainingMs(array $run): int
    {
        return $run['served_at'] === null ? self::SECONDS_PER_QUESTION * 1000
            : max(0, (int) round(($run['served_at'] + self::SECONDS_PER_QUESTION - self::now()) * 1000));
    }

    private function isOpen(array $run): bool
    {
        return $run['served_at'] !== null && self::now() <= $run['served_at'] + self::SECONDS_PER_QUESTION + self::GRACE_SECONDS;
    }

    /** A question whose time ran out is closed with whatever was saved, and the next one is due. */
    private function closeIfTimedOut(array $run): array
    {
        if ($run['served_at'] !== null && $this->remainingMs($run) === 0) {
            $run['position']++;
            $run['served_at'] = null;
        }

        return $run;
    }

    /** Keep only this question's options, and only one for single-answer questions. */
    private function selection(int $position, array $ids): array
    {
        $q = self::QUESTIONS[$position - 1];
        $ids = collect($ids)->map(fn ($id) => (int) $id)->unique()
            ->filter(fn ($id) => $id >= 1 && $id <= count($q['options']))->values();

        if ($q['type'] !== 'multi_select') {
            $ids = $ids->take(1);
        }

        return $ids->all();
    }

    /** @return Collection<int, Fluent> */
    private function options(array $question): Collection
    {
        return collect($question['options'])->map(fn ($body, $i) => new Fluent(['id' => $i + 1, 'body' => $body]));
    }

    private function section(): Fluent
    {
        return new Fluent([
            'title' => 'Practice section',
            'position' => 1,
            'instructions' => 'These questions are only for practice. Try choosing an answer, changing it, and pressing Next. '
                .'Let one question run out of time to see what happens. You can also try leaving the page for a moment.',
        ]);
    }

    /** @param  'intro'|'question'  $screen */
    private function screen(Request $request, string $screen, string $title, array $data): View|JsonResponse
    {
        $urls = ExamScreenUrls::practice();

        if ($request->header('X-Exam-Screen') === '1') {
            return response()->json([
                'screen' => $screen,
                'title' => $title,
                'html' => view('candidate.exam.partials.'.$screen, $data + ['urls' => $urls])->render(),
            ]);
        }

        return view('candidate.exam.question', ['screen' => $screen, 'title' => 'Practice · '.$title, 'data' => $data, 'urls' => $urls, 'practice' => true]);
    }

    private function leaveTo(Request $request, string $url): RedirectResponse|JsonResponse
    {
        return $request->header('X-Exam-Screen') === '1' ? response()->json(['redirect' => $url]) : redirect($url);
    }

    private function afterAction(Request $request): View|RedirectResponse|JsonResponse
    {
        return $request->header('X-Exam-Screen') === '1' ? $this->take($request) : redirect()->route('practice.take');
    }
}
