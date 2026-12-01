<?php

namespace App\Http\Controllers\Intern;

use App\Http\Controllers\Controller;
use App\Support\SingleDeviceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS = 5; // wrong passwords per minute, per email and IP

    public function create(): View|RedirectResponse
    {
        if (Auth::guard('applicant')->check()) {
            return redirect()->route('intern.dashboard');
        }

        return view('intern.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = strtolower(trim($data['email']));
        $throttleKey = 'intern-login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => 'Too many attempts. Please wait '.RateLimiter::availableIn($throttleKey).' seconds and try again.',
            ]);
        }

        if (! Auth::guard('applicant')->attempt(['email' => $email, 'password' => $data['password']], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['email' => 'The email or password is not correct.']);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        $sessionToken = SingleDeviceSession::token($request);
        Auth::guard('applicant')->user()->forceFill([
            'active_session_token_hash' => SingleDeviceSession::hashToken($sessionToken),
        ])->save();

        return redirect()->intended(route('intern.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $applicant = Auth::guard('applicant')->user();
        $sessionToken = $request->session()->get(SingleDeviceSession::SESSION_KEY);

        if (is_string($sessionToken) && $applicant?->active_session_token_hash === SingleDeviceSession::hashToken($sessionToken)) {
            $applicant->forceFill(['active_session_token_hash' => null])->save();
        }

        Auth::guard('applicant')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('intern.login');
    }
}
