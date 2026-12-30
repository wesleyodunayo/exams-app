<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Support\SingleDeviceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** Students sign in with email and password. Signing in on another device signs the first one out. */
class LoginController extends Controller
{
    private const MAX_ATTEMPTS = 5; // wrong passwords per minute, per email and IP

    public function create(): View|RedirectResponse
    {
        if (Auth::guard('prep')->check()) {
            return redirect()->route('prep.home');
        }

        return view('prep.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        $email = strtolower(trim($data['email']));
        $throttleKey = 'prep-login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages(['email' => 'Too many attempts. Please wait '.RateLimiter::availableIn($throttleKey).' seconds and try again.']);
        }

        if (! Auth::guard('prep')->attempt(['email' => $email, 'password' => $data['password'], 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages(['email' => 'The email or password is not correct.']);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        Auth::guard('prep')->user()->forceFill(['active_session_token_hash' => SingleDeviceSession::hashToken(SingleDeviceSession::token($request))])->save();

        return redirect()->intended(route('prep.home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('prep')->user()?->forceFill(['active_session_token_hash' => null])->save();
        Auth::guard('prep')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('prep.login');
    }
}
