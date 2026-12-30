<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\PrepCode;
use App\Models\PrepCodeBatch;
use App\Models\PrepTest;
use App\Support\Spreadsheet;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/** Batches of access codes the organisation sells, each code opening practice tests for a number of days. */
class PrepCodeController extends Controller
{
    public function index(): View
    {
        $batches = PrepCodeBatch::with('tests')
            ->withCount(['codes', 'codes as used_count' => fn ($q) => $q->whereNotNull('used_at')])
            ->latest('id')->get();

        return view('officer.prep.codes.index', ['batches' => $batches, 'tests' => PrepTest::orderBy('title')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'count' => ['required', 'integer', 'between:1,'.PrepCodeBatch::MOST_CODES],
            'days' => ['required', 'integer', 'between:1,'.PrepCodeBatch::MOST_DAYS],
            'all_tests' => ['required', 'boolean'],
            'tests' => ['array', 'required_if:all_tests,0'],
            'tests.*' => ['integer', 'exists:prep_tests,id'],
        ], [
            'count.between' => 'Make between 1 and '.PrepCodeBatch::MOST_CODES.' codes at a time.',
            'days.between' => 'Access must last between 1 and '.PrepCodeBatch::MOST_DAYS.' days.',
            'tests.required_if' => 'Choose the practice tests these codes open.',
        ]);

        $batch = DB::transaction(function () use ($data, $request) {
            $batch = PrepCodeBatch::create([
                'name' => $data['name'],
                'days' => $data['days'],
                'all_tests' => (bool) $data['all_tests'],
                'created_by' => $request->user()->id,
            ]);
            if (! $batch->all_tests) {
                $batch->tests()->sync($data['tests']);
            }
            $batch->makeCodes((int) $data['count']);

            return $batch;
        });

        return redirect()->route('officer.prep.codes.show', $batch)->with('status', $data['count'].' access code(s) made. Download them to sell.');
    }

    public function show(PrepCodeBatch $batch): View
    {
        $batch->load('tests', 'creator');
        $codes = $batch->codes()->with('student')->orderBy('id')->paginate(100);
        $counts = $batch->codes()->toBase()
            ->selectRaw('count(*) as total, count(used_at) as used, sum(case when used_at is null and withdrawn_at is not null then 1 else 0 end) as withdrawn')
            ->first();

        return view('officer.prep.codes.show', compact('batch', 'codes', 'counts'));
    }

    /** The codes, to print or sell. Only those still unused, unless all are asked for. */
    public function download(Request $request, PrepCodeBatch $batch): Response
    {
        $codes = $batch->codes()->orderBy('id')
            ->when(! $request->boolean('all'), fn ($q) => $q->whereNull('used_at')->whereNull('withdrawn_at'))
            ->get();

        $rows = $codes->map(fn (PrepCode $code) => [$code->code, $batch->days, ucfirst($code->state()), $code->used_at?->format('Y-m-d H:i') ?? '']);

        return Spreadsheet::download('access-codes-'.str($batch->name)->slug(), ['code', 'days of access', 'state', 'first used'], $rows, Spreadsheet::format($request->query('format')));
    }

    /** Stops every unused code in the batch from working, for example when a list of codes leaks. Codes already used keep working. */
    public function withdraw(PrepCodeBatch $batch): RedirectResponse
    {
        $withdrawn = $batch->codes()->whereNull('used_at')->whereNull('withdrawn_at')->update(['withdrawn_at' => now()]);

        return redirect()->route('officer.prep.codes.show', $batch)->with('status', $withdrawn.' unused code(s) withdrawn. They no longer work.');
    }
}
