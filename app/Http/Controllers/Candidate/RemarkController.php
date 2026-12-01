<?php

namespace App\Http\Controllers\Candidate;

use App\Http\Controllers\Controller;
use App\Models\Appeal;
use App\Models\Result;
use App\Services\AppealService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A candidate who signed in to read results (number and PIN, or emailed code) asks for one result to be checked.
 * Only the registrations opened in that reading session are allowed.
 */
class RemarkController extends Controller
{
    public function create(Request $request, Result $result): View|RedirectResponse
    {
        $this->authorizeReading($request, $result);

        if ($reason = Appeal::blockedReason($result->load('exam'))) {
            return redirect()->route('myresults.show')->with('error', $reason);
        }

        $candidate = $result->registration->candidate;

        return view('candidate.results.remark', ['result' => $result, 'candidate' => $candidate]);
    }

    public function store(Request $request, Result $result, AppealService $appeals): RedirectResponse
    {
        $this->authorizeReading($request, $result);

        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Appeal::CATEGORIES))],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['details.min' => 'Please tell us a little more, at least a sentence.']);

        try {
            $appeal = $appeals->open($result->registration, $data['category'], $data['details'], 'candidate');
        } catch (\DomainException $e) {
            return redirect()->route('myresults.show')->with('error', $e->getMessage());
        }

        return redirect()->route('myresults.show')->with('status', "Your request {$appeal->reference} has been received. The exam office will check it and record a decision here.");
    }

    /** The candidate must have opened this very result in their current reading session. */
    private function authorizeReading(Request $request, Result $result): void
    {
        $held = $request->session()->get('my_results');

        abort_unless(
            is_array($held)
                && ($held['until'] ?? 0) >= now()->getTimestamp()
                && in_array($result->exam_registration_id, $held['ids'] ?? [], true),
            403,
            'Open your results again with your number and PIN, then ask for the remark from there.'
        );
    }
}
