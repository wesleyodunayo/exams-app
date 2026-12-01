<?php

namespace App\Http\Controllers\Intern;

use App\Http\Controllers\Controller;
use App\Models\Appeal;
use App\Models\Result;
use App\Services\AppealService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** A signed-in intern applicant asks for their own result to be checked. */
class RemarkController extends Controller
{
    public function create(Request $request, Result $result): View|RedirectResponse
    {
        $this->authorizeOwner($request, $result);

        if ($reason = Appeal::blockedReason($result->load('exam'))) {
            return redirect()->route('intern.dashboard')->with('error', $reason);
        }

        return view('intern.remark', ['result' => $result]);
    }

    public function store(Request $request, Result $result, AppealService $appeals): RedirectResponse
    {
        $this->authorizeOwner($request, $result);

        $data = $request->validate([
            'category' => ['required', 'in:'.implode(',', array_keys(Appeal::CATEGORIES))],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['details.min' => 'Please tell us a little more, at least a sentence.']);

        try {
            $appeal = $appeals->open($result->registration, $data['category'], $data['details'], 'candidate');
        } catch (\DomainException $e) {
            return redirect()->route('intern.dashboard')->with('error', $e->getMessage());
        }

        return redirect()->route('intern.dashboard')->with('status', "Your request {$appeal->reference} has been received. The exam office will check it and record a decision here.");
    }

    private function authorizeOwner(Request $request, Result $result): void
    {
        $registration = $result->registration;

        abort_unless(
            $registration && $registration->candidate_type === 'applicant' && (int) $registration->candidate_id === (int) $request->user('applicant')->id,
            403
        );
    }
}
