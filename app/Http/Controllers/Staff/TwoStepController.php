<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\StaffLog;
use App\Models\User;
use App\Support\StaffTwoStep;
use App\Support\TwoFactor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Two-step sign-in for staff: setting up an authenticator app, and the code it shows at each sign-in.
 * Super admins must have it; anyone else may turn it on. App\Http\Middleware\EnsureStaffAccountReady
 * keeps every other page shut until the code is given.
 */
class TwoStepController extends Controller
{
    private const PENDING_SECRET = 'staff_two_step_pending_secret';

    private const MAX_ATTEMPTS = 5; // wrong codes per minute, per account

    public function setup(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasTwoFactor()) {
            return redirect()->route('account.password.edit');
        }

        // The same secret until it is confirmed, so reloading the page does not change the QR code
        $secret = $request->session()->get(self::PENDING_SECRET) ?? TwoFactor::newSecret();
        $request->session()->put(self::PENDING_SECRET, $secret);

        return view('account.two-step.setup', [
            'secret' => trim(chunk_split($secret, 4, ' ')),
            'qr' => TwoFactor::qrSvg(TwoFactor::uri($user, $secret)),
            'required' => $user->mustHaveTwoFactor(),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $secret = $request->session()->get(self::PENDING_SECRET);
        $request->validate(['code' => ['required', 'string', 'max:10']]);

        if ($user->hasTwoFactor() || ! $secret) {
            return redirect()->route('two-step.setup');
        }

        $this->throttle($user);

        if (! TwoFactor::verify($user, $secret, (string) $request->input('code'))) {
            RateLimiter::hit($this->throttleKey($user), 60);

            throw ValidationException::withMessages(['code' => 'That code is not right. Type the code the app shows now.']);
        }

        $recovery = TwoFactor::newRecoveryCodes();
        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $recovery['hashes'],
            'two_factor_confirmed_at' => now(),
        ])->save();

        $request->session()->forget(self::PENDING_SECRET);
        $request->session()->regenerate();
        StaffTwoStep::markPassed($request, $user);
        StaffLog::record($user->id, 'two_step_on');

        return redirect()->route('two-step.recovery-codes')->with('recovery_codes', $recovery['codes']);
    }

    /** Shown once, straight after setting up. */
    public function recoveryCodes(Request $request): View|RedirectResponse
    {
        $codes = $request->session()->get('recovery_codes');

        return $codes
            ? view('account.two-step.recovery-codes', ['codes' => $codes])
            : redirect()->route('staff.dashboard');
    }

    public function challenge(Request $request): View|RedirectResponse
    {
        if (! StaffTwoStep::isWaitingFor($request, $request->user())) {
            return redirect()->route('staff.dashboard');
        }

        return view('account.two-step.challenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->validate(['code' => ['nullable', 'string', 'max:10'], 'recovery_code' => ['nullable', 'string', 'max:20']]);

        if (! $user->hasTwoFactor()) {
            return redirect()->route('staff.dashboard');
        }

        $this->throttle($user);

        $withRecoveryCode = $request->filled('recovery_code');
        $passed = $withRecoveryCode
            ? TwoFactor::useRecoveryCode($user, (string) $request->input('recovery_code'))
            : TwoFactor::verify($user, (string) $user->two_factor_secret, (string) $request->input('code'));

        if (! $passed) {
            RateLimiter::hit($this->throttleKey($user), 60);
            StaffLog::record($user->id, 'two_step_failed');

            throw ValidationException::withMessages([
                $withRecoveryCode ? 'recovery_code' : 'code' => 'That code is not right, or has been used already.',
            ]);
        }

        RateLimiter::clear($this->throttleKey($user));
        $request->session()->regenerate();
        StaffTwoStep::markPassed($request, $user);

        if ($withRecoveryCode) {
            $left = count((array) $user->two_factor_recovery_codes);
            StaffLog::record($user->id, 'recovery_code_used', "{$left} left");

            return redirect()->route('account.password.edit')->with('error', "You used a recovery code; {$left} are left. If you have a new phone, press Set it up again below.");
        }

        return redirect()->intended(route('staff.dashboard'));
    }

    /** For a new phone, or to turn it off: the person's own password is asked again. */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('twoStep', ['two_step_password' => ['required', 'current_password']], ['two_step_password.current_password' => 'The password is not correct.']);

        $user = $request->user();
        $user->forgetTwoFactor();
        StaffLog::record($user->id, 'two_step_off');

        return redirect()->route($user->mustHaveTwoFactor() ? 'two-step.setup' : 'account.password.edit')
            ->with('status', 'Two-step sign-in is off. Set it up again with your phone.');
    }

    private function throttleKey(User $user): string
    {
        return 'staff-two-step:'.$user->id;
    }

    private function throttle(User $user): void
    {
        if (RateLimiter::tooManyAttempts($this->throttleKey($user), self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'code' => 'Too many wrong codes. Please try again in '.RateLimiter::availableIn($this->throttleKey($user)).' seconds.',
            ]);
        }
    }
}
