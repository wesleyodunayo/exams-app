<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\PracticeQuestion;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The questions of the practice exam anyone can try at /practice. Exam officers and the super admin
 * set them here. They are shown to the public, so they must never be real exam questions.
 */
class PracticeQuestionController extends Controller
{
    public function index(): View
    {
        return view('officer.practice.index', [
            'questions' => PracticeQuestion::inOrder()->get(),
            'seconds' => Settings::int('practice.seconds_per_question'),
        ]);
    }

    public function create(): View|RedirectResponse
    {
        if (PracticeQuestion::count() >= PracticeQuestion::MAX_QUESTIONS) {
            return redirect()->route('officer.practice.index')->with('error', 'The practice exam can have at most '.PracticeQuestion::MAX_QUESTIONS.' questions. Delete one first.');
        }

        return view('officer.practice.form', [
            'question' => new PracticeQuestion(['type' => 'single_choice', 'options' => [], 'correct' => [], 'is_active' => true,
                'position' => (int) PracticeQuestion::max('position') + 1]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (PracticeQuestion::count() >= PracticeQuestion::MAX_QUESTIONS) {
            return redirect()->route('officer.practice.index')->with('error', 'The practice exam can have at most '.PracticeQuestion::MAX_QUESTIONS.' questions. Delete one first.');
        }

        PracticeQuestion::create($this->validated($request));

        return redirect()->route('officer.practice.index')->with('status', 'Practice question added.');
    }

    public function edit(PracticeQuestion $question): View
    {
        return view('officer.practice.form', ['question' => $question]);
    }

    public function update(Request $request, PracticeQuestion $question): RedirectResponse
    {
        $question->update($this->validated($request));

        return redirect()->route('officer.practice.index')->with('status', 'Practice question saved. Runs already under way keep the old version.');
    }

    public function destroy(PracticeQuestion $question): RedirectResponse
    {
        $question->delete();

        return redirect()->route('officer.practice.index')->with('status', 'Practice question deleted.');
    }

    /**
     * Blank answer boxes are dropped and the rest renumbered, keeping the ticks on the right ones.
     *
     * @return array{stem: string, type: string, options: list<string>, correct: list<int>, position: int, is_active: bool}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'stem' => ['required', 'string', 'max:1000'],
            'type' => ['required', Rule::in(array_keys(PracticeQuestion::TYPES))],
            'options' => ['nullable', 'array', 'max:'.PracticeQuestion::MAX_OPTIONS],
            'options.*' => ['nullable', 'string', 'max:300'],
            'correct' => ['nullable', 'array'],
            'correct.*' => ['integer', 'min:1', 'max:'.PracticeQuestion::MAX_OPTIONS],
            'position' => ['required', 'integer', 'min:0', 'max:1000'],
        ], [
            'stem.required' => 'Write the question.',
        ]);

        $ticked = collect($data['correct'] ?? [])->map(fn ($n) => (int) $n);

        if ($data['type'] === 'true_false') {
            $options = ['True', 'False'];
            $correct = $ticked->filter(fn ($n) => $n <= 2)->take(1)->values()->all();
        } else {
            $options = [];
            $correct = [];
            foreach (array_values($data['options'] ?? []) as $i => $text) {
                if (trim((string) $text) === '') {
                    continue;
                }
                $options[] = trim($text);
                if ($ticked->contains($i + 1)) {
                    $correct[] = count($options);
                }
            }

            if (count($options) < 2) {
                throw ValidationException::withMessages(['options' => 'Give at least two answers.']);
            }
        }

        if ($correct === []) {
            throw ValidationException::withMessages(['correct' => 'Tick the correct answer.']);
        }

        if ($data['type'] === 'single_choice' && count($correct) > 1) {
            throw ValidationException::withMessages(['correct' => 'This question has one correct answer, so tick only one. Choose "Several correct answers" to allow more.']);
        }

        return [
            'stem' => trim($data['stem']),
            'type' => $data['type'],
            'options' => $options,
            'correct' => $correct,
            'position' => (int) $data['position'],
            'is_active' => $request->boolean('is_active'),
        ];
    }
}
