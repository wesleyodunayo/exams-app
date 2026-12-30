<?php

namespace App\Http\Middleware;

use App\Models\ExamRegistration;
use App\Support\CentreNetwork;
use App\Support\SingleDeviceSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects the candidate pages. The signed-in registration id lives in the session;
 * it is re-checked on every request.
 */
class CandidateAuth
{
    public const SESSION_KEY = 'candidate_registration_id';

    public function handle(Request $request, Closure $next): Response
    {
        $id = $request->session()->get(self::SESSION_KEY);
        $registration = $id ? ExamRegistration::with('examSession')->find($id) : null;

        if (! $registration || ! $registration->canStillSignIn()) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('candidate.login');
        }

        $activeSessionTokenHash = $registration->active_session_token_hash;
        $sessionToken = $request->session()->get(SingleDeviceSession::SESSION_KEY);

        if ($activeSessionTokenHash && (! is_string($sessionToken) || ! hash_equals($activeSessionTokenHash, SingleDeviceSession::hashToken($sessionToken)))) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('candidate.login');
        }

        // Moved off the exam centre's network part way. The exam page's own requests are told to reload, and the
        // page that loads then signs the candidate out with the reason, so the message is not lost on the way.
        if (! CentreNetwork::allows($registration, $request->ip())) {
            CentreNetwork::recordRefusal($registration, $request->ip(), 'during the exam');

            if ($request->expectsJson()) {
                return response()->json(['reload' => true], 409);
            }

            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('candidate.login')->withErrors(['exam_number' => CentreNetwork::REFUSED]);
        }

        $request->attributes->set('registration', $registration);

        return $next($request);
    }
}
