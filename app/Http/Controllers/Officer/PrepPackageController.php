<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\PrepCodeBatch;
use App\Models\PrepPackage;
use App\Models\PrepPurchase;
use App\Models\PrepTest;
use App\Services\PracticeSales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Practice test access put on sale for students to buy online, and what they bought. */
class PrepPackageController extends Controller
{
    public function index(PracticeSales $sales): View
    {
        return view('officer.prep.packages.index', [
            'packages' => PrepPackage::with('tests')->withCount(['purchases as sold_count' => fn ($q) => $q->where('status', 'paid')])->orderBy('price_naira')->get(),
            'purchases' => PrepPurchase::with('student')->where('status', '!=', 'pending')->latest('id')->limit(50)->get(),
            'salesOpen' => $sales->isOpen(),
        ]);
    }

    public function create(): View
    {
        return view('officer.prep.packages.form', ['package' => new PrepPackage(['all_tests' => true, 'is_on_sale' => true, 'days' => 30]), 'tests' => PrepTest::orderBy('title')->get()]);
    }

    public function store(Request $request): RedirectResponse
    {
        [$attributes, $testIds] = $this->validated($request);

        DB::transaction(function () use ($attributes, $testIds) {
            PrepPackage::create($attributes)->tests()->sync($testIds);
        });

        return redirect()->route('officer.prep.packages.index')->with('status', "\"{$attributes['name']}\" saved.");
    }

    public function edit(PrepPackage $package): View
    {
        return view('officer.prep.packages.form', ['package' => $package->load('tests'), 'tests' => PrepTest::orderBy('title')->get()]);
    }

    public function update(Request $request, PrepPackage $package): RedirectResponse
    {
        [$attributes, $testIds] = $this->validated($request);

        DB::transaction(function () use ($package, $attributes, $testIds) {
            $before = [$package->days, $package->all_tests, $package->tests()->pluck('prep_tests.id')->sort()->values()->all()];
            $package->update($attributes);
            $package->tests()->sync($testIds);

            // Codes already sold keep what they gave; new sales go in a new batch that matches
            if ($before !== [$package->days, $package->all_tests, collect($testIds)->sort()->values()->all()]) {
                $package->forceFill(['prep_code_batch_id' => null])->save();
            }
        });

        return redirect()->route('officer.prep.packages.index')->with('status', "\"{$package->name}\" saved.");
    }

    /** @return array{0: array{name: string, description: ?string, price_naira: int, days: int, all_tests: bool, is_on_sale: bool}, 1: list<int>} */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'price_naira' => ['required', 'integer', 'between:100,'.PrepPackage::MOST_NAIRA],
            'days' => ['required', 'integer', 'between:1,'.PrepCodeBatch::MOST_DAYS],
            'all_tests' => ['required', 'boolean'],
            'tests' => ['array', 'required_if:all_tests,0'],
            'tests.*' => ['integer', 'exists:prep_tests,id'],
            'is_on_sale' => ['boolean'],
        ], [
            'price_naira.between' => 'The price must be between ₦100 and ₦'.number_format(PrepPackage::MOST_NAIRA).'.',
            'tests.required_if' => 'Choose the practice tests this opens.',
        ]);

        $allTests = (bool) $data['all_tests'];

        return [[
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_naira' => (int) $data['price_naira'],
            'days' => (int) $data['days'],
            'all_tests' => $allTests,
            'is_on_sale' => $request->boolean('is_on_sale'),
        ], $allTests ? [] : array_map('intval', $data['tests'])];
    }
}
