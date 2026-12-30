<?php

namespace App\Http\Controllers\Invigilator;

use App\Http\Controllers\Concerns\GuardsInvigilation;
use App\Http\Controllers\Controller;
use App\Models\Attempt;
use App\Models\AttemptEvent;
use App\Models\ExamRegistration;
use App\Models\ExamSession;
use App\Services\TimeGrantService;
use App\Support\OrgType;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * When something goes wrong during a sitting: give one candidate time back, give everyone time back,
 * or pause and resume the whole sitting. Invigilators, exam officers and the super admin can all do this.
 */
class TimeGrantController extends Controller
{
    use GuardsInvigilation;

    public function __construct(private TimeGrantService $grants) {}

    // ---- One candidate

    public function create(Request $request, ExamRegistration $registration): View|RedirectResponse
    {
        $sitting = $registration->examSession;
        abort_if(! $sitting, 404);
        $this->guard($request, $sitting);

        $attempt = Attempt::where('exam_registration_id', $registration->id)->latest('id')->first();

        if (! $attempt) {
            return redirect()->route('invigilator.sittings.show', $sitting)->with('error', 'This '.OrgType::person().' has not started the exam, so there is no time to give back.');
        }

        $plan = $this->grants->plan($attempt);
        $limit = Settings::int('exam.max_time_grants');
        $used = $this->grants->used($attempt);

        return view('invigilator.time', [
            'registration' => $registration->load('exam'),
            'sitting' => $sitting,
            'candidate' => $registration->candidate,
            'attempt' => $attempt,
            'plan' => $plan,
            'total' => $attempt->questions()->count(),
            'limited' => $this->grants->isLimited($request->user()),
            'limit' => $limit,
            'used' => $used,
            'events' => AttemptEvent::where('attempt_id', $attempt->id)->latest('id')->limit(8)->get(),
        ]);
    }

    public function store(Request $request, ExamRegistration $registration): RedirectResponse
    {
        $sitting = $registration->examSession;
        abort_if(! $sitting, 404);
        $this->guard($request, $sitting);

        $data = $request->validate([
            'seconds' => ['required', 'integer', 'min:5', 'max:3600'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'reason.required' => 'Say what happened.',
            'reason.min' => 'Say what happened, in at least 5 characters.',
            'seconds.required' => 'Say how many seconds to give back.',
        ]);

        $attempt = Attempt::where('exam_registration_id', $registration->id)->latest('id')->first();
        abort_if(! $attempt, 404);

        try {
            $done = $this->grants->grant($attempt, $request->user(), (int) $data['seconds'], $data['reason']);
        } catch (\DomainException $e) {
            return redirect()->route('invigilator.time.create', $registration)->with('error', $e->getMessage())->withInput();
        }

        $what = match ($done['mode']) {
            'extend' => "Question {$done['position']} now has {$done['seconds']} seconds.",
            'extend_exam' => "The exam now has {$done['seconds']} more seconds.",
            'reopen_exam' => "The exam was reopened with {$done['seconds']} seconds. Ask the ".OrgType::person().' to refresh their page.',
            'reopen_submitted' => "The exam was reopened at question {$done['position']} with {$done['seconds']} seconds. Ask the ".OrgType::person().' to refresh their page.',
            default => "Question {$done['position']} was put back with {$done['seconds']} seconds. Ask the ".OrgType::person().' to refresh their page.',
        };

        return redirect()->route('invigilator.sittings.show', $sitting)->with('status', $what);
    }

    // ---- The whole sitting

    public function pause(Request $request, ExamSession $sitting): RedirectResponse
    {
        $this->guard($request, $sitting);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']], ['reason.required' => 'Say why the sitting is being paused.', 'reason.min' => 'Say why, in at least 5 characters.']);

        return $this->attempt($sitting, function () use ($request, $sitting, $data) {
            $this->grants->pause($sitting, $request->user(), $data['reason']);

            return 'The sitting is paused. Every clock is stopped and '.OrgType::people().' see a waiting screen.';
        });
    }

    public function resume(Request $request, ExamSession $sitting): RedirectResponse
    {
        $this->guard($request, $sitting);

        return $this->attempt($sitting, function () use ($request, $sitting) {
            $seconds = $this->grants->resume($sitting, $request->user());

            return 'The sitting has resumed. Everyone gets back exactly the time they had, and the sitting now ends '.$sitting->fresh()->ends_at->format('g:i A').'. It was paused for '.($seconds >= 60 ? round($seconds / 60, 1).' minutes' : $seconds.' seconds').'.';
        });
    }

    public function giveAll(Request $request, ExamSession $sitting): RedirectResponse
    {
        $this->guard($request, $sitting);
        $data = $request->validate([
            'seconds' => ['required', 'integer', 'min:5', 'max:3600'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], ['reason.required' => 'Say what happened.', 'reason.min' => 'Say what happened, in at least 5 characters.']);

        return $this->attempt($sitting, function () use ($request, $sitting, $data) {
            $done = $this->grants->grantAll($sitting, $request->user(), (int) $data['seconds'], $data['reason']);

            return $done['given'] === 0
                ? 'Nobody needed time back. Only '.OrgType::people().' whose connection looks to have been lost are changed.'
                : "{$done['given']} ".OrgType::person()."(s) were given time back. {$done['skipped']} were left alone because they did not look affected. Ask the affected ".OrgType::people().' to refresh their page.';
        });
    }

    /** Run an action and turn a refusal into a message. */
    private function attempt(ExamSession $sitting, \Closure $do): RedirectResponse
    {
        try {
            return redirect()->route('invigilator.sittings.show', $sitting)->with('status', $do());
        } catch (\DomainException $e) {
            return redirect()->route('invigilator.sittings.show', $sitting)->with('error', $e->getMessage());
        }
    }
}
