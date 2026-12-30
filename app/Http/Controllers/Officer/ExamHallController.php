<?php

namespace App\Http\Controllers\Officer;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\HallTransfer;
use App\Support\HallPackage;
use App\Support\HallResults;
use App\Support\OrgType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Sending an exam to an exam-hall server, and downloading the package that takes it there. */
class ExamHallController extends Controller
{
    /** Lock the exam here and make its hall key. The package is downloaded next. */
    public function send(Request $request, Exam $exam): RedirectResponse
    {
        if ($problems = HallPackage::problemsWith($exam)) {
            return redirect()->route('officer.exams.show', $exam)->with('error', 'The exam cannot go to the hall yet. '.implode(' ', $problems));
        }

        $exam->hallTransfers()->create([
            'package_id' => (string) Str::uuid(),
            'hall_key' => HallTransfer::newKey(),
            'sent_by' => $request->user()->id,
            'sent_at' => now(),
        ]);

        return redirect()->route('officer.exams.show', $exam)
            ->with('status', 'The exam is now locked here. Download the hall package and give the hall key to whoever sets up the hall computer.');
    }

    /** The package for the hall computer, made afresh each time from the locked exam. */
    public function export(Exam $exam): BinaryFileResponse|RedirectResponse
    {
        $transfer = $exam->openHallTransfer();

        if (! $transfer) {
            return redirect()->route('officer.exams.show', $exam)->with('error', 'This exam is not being sent to an exam hall.');
        }

        $package = HallPackage::export($transfer);

        return response()->download($package['path'], HallPackage::fileName($exam), ['Content-Type' => 'application/octet-stream'])->deleteFileAfterSend();
    }

    /**
     * Call the exam back without results, for example when the hall trip is off. Anything done at the
     * hall afterwards cannot come back, so the reason is kept.
     */
    public function cancel(Request $request, Exam $exam): RedirectResponse
    {
        $request->validate(['reason' => ['required', 'string', 'max:500']], [
            'reason.required' => 'Say why the exam is being called back.',
        ]);

        $transfer = $exam->openHallTransfer();

        if (! $transfer) {
            return redirect()->route('officer.exams.show', $exam)->with('error', 'This exam is not at an exam hall.');
        }

        $transfer->update([
            'cancelled_by' => $request->user()->id,
            'cancelled_at' => now(),
            'cancel_reason' => $request->input('reason'),
        ]);

        return redirect()->route('officer.exams.show', $exam)
            ->with('status', 'The exam is back and unlocked here. Results from that hall package can no longer be added, so do not run the exam with it.');
    }

    /** The results file from the hall: put the results in place and unlock the exam. */
    public function import(Request $request, Exam $exam): RedirectResponse
    {
        $request->validate(['results' => ['required', 'file', 'max:204800']], [
            'results.required' => 'Choose the results file from the hall computer.',
            'results.max' => 'The results file is larger than 200 MB.',
        ]);

        $transfer = $exam->openHallTransfer();

        if (! $transfer) {
            return redirect()->route('officer.exams.show', $exam)->with('error', 'This exam is not at an exam hall.');
        }

        try {
            $counts = HallResults::import($transfer, $request->file('results')->getRealPath(), $request->user());
        } catch (RuntimeException $e) {
            return redirect()->route('officer.exams.show', $exam)->with('error', $e->getMessage());
        }

        $added = $counts['added_candidates'] ? " {$counts['added_candidates']} ".OrgType::person().'(s) added in the hall were added here too.' : '';

        return redirect()->route('officer.exams.show', $exam)
            ->with('status', "The results are back: {$counts['results']} result(s) from {$counts['attempts']} attempt(s). The exam is unlocked.{$added}");
    }
}
