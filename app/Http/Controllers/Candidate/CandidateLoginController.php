<?php

namespace App\Http\Controllers\Candidate;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CandidateAuth;
use App\Models\ExamRegistration;
use App\Support\CentreNetwork;
use App\Support\Settings;
use App\Support\SingleDeviceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class CandidateLoginController extends Controller
{
    private const MAX_REQUESTS = 10;      // login requests per minute, per number and IP

    public function create(Request $request): View|RedirectResponse
    {
        if ($request->session()->has(CandidateAuth::SESSION_KEY)) {
            return redirect()->route('candidate.dashboard');
        }

        return view('candidate.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'exam_number' => ['required', 'string', 'max:30'],
            'pin' => ['required', 'digits:6'],
        ]);

        // File numbers and application numbers are stored in upper case
        $number = strtoupper(trim($data['exam_number']));
        $throttleKey = 'candidate-login:'.$number.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_REQUESTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'exam_number' => "Too many attempts. Please wait {$seconds} seconds and try again.",
            ]);
        }

        $registration = ExamRegistration::findAdmittedFor($number);

        if ($registration?->locked_at) {
            throw ValidationException::withMessages([
                'exam_number' => 'This account is locked. Please ask an invigilator to unlock it.',
            ]);
        }

        if (! $registration || ! $registration->pinIsValid($data['pin'])) {
            RateLimiter::hit($throttleKey, 60);

            if ($registration && $registration->recordFailedPin(Settings::int('exam.max_wrong_pins'))) {
                throw ValidationException::withMessages([
                    'exam_number' => 'Too many wrong PINs. This account is now locked. Please ask an invigilator to unlock it.',
                ]);
            }

            // One message for every other failure, so the page does not reveal which part was wrong
            throw ValidationException::withMessages([
                'exam_number' => 'We could not sign you in. Check your number and PIN, and make sure an invigilator has admitted you.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $registration->resetPinAttempts();

        if ($registration->exam?->isInHall()) {
            throw ValidationException::withMessages([
                'exam_number' => 'This exam is taking place at the exam hall. Please sign in on a computer in the hall.',
            ]);
        }

        // The right PIN, from the wrong place: not a wrong PIN, but no exam either
        if (! CentreNetwork::allows($registration, $request->ip())) {
            CentreNetwork::recordRefusal($registration, $request->ip(), 'signing in');

            throw ValidationException::withMessages(['exam_number' => CentreNetwork::REFUSED]);
        }

        $request->session()->regenerate();
        $sessionToken = SingleDeviceSession::token($request);
        $registration->forceFill(['active_session_token_hash' => SingleDeviceSession::hashToken($sessionToken)])->save();
        $request->session()->put(CandidateAuth::SESSION_KEY, $registration->id);

        return redirect()->route('candidate.dashboard');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $registration = ExamRegistration::find($request->session()->get(CandidateAuth::SESSION_KEY));
        $sessionToken = $request->session()->get(SingleDeviceSession::SESSION_KEY);

        if (is_string($sessionToken) && $registration?->active_session_token_hash === SingleDeviceSession::hashToken($sessionToken)) {
            $registration->forceFill(['active_session_token_hash' => null])->save();
        }

        $request->session()->forget(CandidateAuth::SESSION_KEY);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('candidate.login');
    }
}
