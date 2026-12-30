<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\PrepTest;
use App\Models\Topic;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Practice tests drawn from the practice bank, which students reach with access codes. */
class PrepTestController extends Controller
{
    public function index(): View
    {
        $tests = PrepTest::with('topics')->orderBy('title')->get();

        return view('officer.prep.tests.index', compact('tests'));
    }

    public function create(): View
    {
        return view('officer.prep.tests.form', ['test' => new PrepTest(['mode' => 'study']), 'topics' => $this->topics(), 'counts' => []]);
    }

    public function store(Request $request): RedirectResponse
    {
        $test = DB::transaction(function () use ($request) {
            [$attributes, $counts] = $this->validated($request);
            $test = PrepTest::create($attributes + ['created_by' => $request->user()->id]);
            $this->saveTopics($test, $counts);

            return $test;
        });

        return redirect()->route('officer.prep.tests.index')->with('status', "Practice test \"{$test->title}\" saved.");
    }

    public function edit(PrepTest $test): View
    {
        return view('officer.prep.tests.form', [
            'test' => $test,
            'topics' => $this->topics(),
            'counts' => $test->topics->pluck('pivot.question_count', 'id')->all(),
        ]);
    }

    public function update(Request $request, PrepTest $test): RedirectResponse
    {
        DB::transaction(function () use ($request, $test) {
            [$attributes, $counts] = $this->validated($request);
            $test->update($attributes);
            $this->saveTopics($test, $counts);
        });

        return redirect()->route('officer.prep.tests.index')->with('status', "Practice test \"{$test->title}\" saved.");
    }

    /** Every topic, with how many approved questions the practice bank has for it. */
    private function topics(): Collection
    {
        return Topic::with('category')
            ->withCount(['questions as approved_count' => fn ($q) => $q->inBank('practice')->where('status', 'approved')])
            ->orderBy('name')->get();
    }

    /** @param array<int, int> $counts */
    private function saveTopics(PrepTest $test, array $counts): void
    {
        $test->topics()->sync(collect($counts)->map(fn (int $count) => ['question_count' => $count])->all());
        $test->load('topics');

        if ($test->is_published && $test->questionsAvailable() === 0) {
            throw ValidationException::withMessages(['is_published' => 'These topics have no approved practice questions yet, so the test cannot be published. Save it unpublished for now.']);
        }
    }

    /** @return array{0: array{title: string, description: ?string, mode: string, minutes: ?int, is_published: bool}, 1: array<int, int>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'mode' => ['required', Rule::in(array_keys(PrepTest::MODES))],
            'minutes' => ['nullable', 'integer', 'between:1,600'],
            'is_published' => ['boolean'],
            'counts' => ['array'],
            'counts.*' => ['nullable', 'integer', 'between:0,'.PrepTest::MOST_PER_TOPIC],
        ], [
            'counts.*.between' => 'Draw between 0 and '.PrepTest::MOST_PER_TOPIC.' questions from a topic.',
            'minutes.between' => 'The time limit must be between 1 and 600 minutes.',
        ]);

        $topicIds = Topic::pluck('id')->all();
        $counts = collect($data['counts'] ?? [])
            ->map(fn ($count) => (int) $count)
            ->filter(fn (int $count, $topicId) => $count > 0 && in_array((int) $topicId, $topicIds, true))
            ->all();

        if ($counts === []) {
            throw ValidationException::withMessages(['counts' => 'Say how many questions to draw from at least one topic.']);
        }

        return [[
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'mode' => $data['mode'],
            'minutes' => $data['minutes'] ?? null,
            'is_published' => $request->boolean('is_published'),
        ], $counts];
    }
}
