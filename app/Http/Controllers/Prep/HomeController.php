<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Models\PrepPackage;
use App\Services\PracticeSales;
use App\Services\PracticeTests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** The student's own page: the tests they can take, how they have done, and adding another code. */
class HomeController extends Controller
{
    private const MAX_TRIES = 10; // wrong codes per minute, per student

    public function show(Request $request, PracticeTests $practice, PracticeSales $sales): View
    {
        $student = $request->user('prep');
        $tests = $student->tests()->with('topics')->orderBy('title')->get();
        $attempts = $student->attempts()->with('test')->latest('id')->get();

        return view('prep.home', [
            'student' => $student,
            'accessEndsAt' => $student->accessEndsAt(),
            'tests' => $tests,
            'attemptsByTest' => $attempts->groupBy('prep_test_id'),
            'recent' => $attempts->whereNotNull('finished_at')->take(10),
            'progress' => $practice->progressByTopic($student),
            'packages' => $sales->isOpen() ? PrepPackage::with('tests')->where('is_on_sale', true)->orderBy('price_naira')->get() : collect(),
        ]);
    }

    public function redeem(Request $request, PracticeTests $practice): RedirectResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:30']]);
        $student = $request->user('prep');

        $throttleKey = 'prep-code-student:'.$student->id;
        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_TRIES)) {
            throw ValidationException::withMessages(['code' => 'Too many tries. Please wait '.RateLimiter::availableIn($throttleKey).' seconds and try again.']);
        }

        try {
            $practice->redeem($student, $request->input('code'));
        } catch (ValidationException $e) {
            RateLimiter::hit($throttleKey, 60);

            throw $e;
        }

        return redirect()->route('prep.home')->with('status', 'Code added. Your access lasts until '.$student->accessEndsAt()->format('j M Y').'.');
    }
}
