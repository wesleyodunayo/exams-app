<?php

namespace App\Http\Controllers\Results;

use App\Http\Controllers\Controller;
use App\Models\Result;
use App\Models\ResultDeduction;
use App\Services\ScoreDeductions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Taking marks off a result by hand, with a reason, and giving them back. */
class DeductionController extends Controller
{
    public function __construct(private ScoreDeductions $deductions) {}

    public function store(Request $request, Result $result): RedirectResponse
    {
        abort_unless($this->deductions->allows($request->user()), 403);

        $data = $request->validate([
            'marks' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:'.(float) $result->total_marks],
            'deduction_reason' => ['required', 'string', 'min:10', 'max:500'],
        ], [
            'marks.required' => 'Say how many marks to take off.',
            'marks.gt' => 'Take off more than 0 marks.',
            'marks.max' => 'That is more than the score as it stands.',
            'marks.decimal' => 'Use at most two decimal places, such as 2.5.',
            'deduction_reason.required' => 'Say why marks are taken off.',
            'deduction_reason.min' => 'Write the reason in at least 10 characters.',
        ]);

        try {
            $this->deductions->deduct($result, $request->user(), (float) $data['marks'], $data['deduction_reason']);
        } catch (\DomainException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return back()->with('status', 'Marks taken off. The score is up to date.');
    }

    public function cancel(Request $request, ResultDeduction $deduction): RedirectResponse
    {
        abort_unless($this->deductions->allows($request->user()), 403);

        $data = $request->validate(['cancel_reason' => ['required', 'string', 'max:500']], [
            'cancel_reason.required' => 'Say why the marks are given back.',
        ]);

        try {
            $this->deductions->cancel($deduction, $request->user(), $data['cancel_reason']);
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('status', 'The marks are given back.');
    }
}
