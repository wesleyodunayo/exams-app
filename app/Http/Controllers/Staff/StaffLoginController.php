<?php

namespace App\Http\Controllers\Staff;

use App\Enums\StaffRole;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SingleDeviceSession;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class StaffLoginController extends Controller
{
    private const MAX_ATTEMPTS = 5; // failed sign-ins per minute, per email and IP

    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect()->route('staff.dashboard');
        }

        return view('staff.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $credentials['email'] = Str::lower(trim($credentials['email']));

        $throttleKey = 'staff-login:'.Str::lower($credentials['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            throw ValidationException::withMessages([
                'email' => "Too many sign-in attempts. Please try again in {$seconds} seconds.",
            ]);
        }

        // Only active accounts can sign in
        $storedEmail = User::query()
            ->whereRaw('LOWER(email) = ?', [$credentials['email']])
            ->value('email');

        if (is_string($storedEmail)) {
            $credentials['email'] = $storedEmail;
        }

        if (! Auth::attempt([...$credentials, 'is_active' => true], $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, 60);

            throw ValidationException::withMessages([
                'email' => 'These details do not match an active account.',
            ]);
        }

        // An account with no valid role has no access
        if (! StaffRole::tryFrom((string) Auth::user()->role)) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'This account has no role yet. Please contact the super admin.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->regenerate();
        $sessionToken = SingleDeviceSession::token($request);
        Auth::user()->forceFill([
            'active_session_token_hash' => SingleDeviceSession::hashToken($sessionToken),
            'last_login_at' => now(),
        ])->save();

        $request->session()->put('just_signed_in', true); // the next staff page lists what is waiting for them

        return redirect()->intended(route('staff.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = Auth::user();

        $sessionToken = $request->session()->get(SingleDeviceSession::SESSION_KEY);

        if (is_string($sessionToken) && $user?->active_session_token_hash === SingleDeviceSession::hashToken($sessionToken)) {
            $user->forceFill(['active_session_token_hash' => null])->save();
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
