<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

/** Remembers, in the session, that a member of staff has given the code from their phone since signing in. */
final class StaffTwoStep
{
    public const SESSION_KEY = 'staff_two_step_passed';

    public static function markPassed(Request $request, User $user): void
    {
        $request->session()->put(self::SESSION_KEY, self::passedFor($user));
    }

    /** Whether the person has two-step sign-in and has not passed it in this session. */
    public static function isWaitingFor(Request $request, User $user): bool
    {
        return $user->hasTwoFactor() && $request->session()->get(self::SESSION_KEY) !== self::passedFor($user);
    }

    /** The account and when its two-step sign-in was set up, so a session stops matching once it is reset. */
    private static function passedFor(User $user): string
    {
        return $user->id.'|'.$user->two_factor_confirmed_at?->getTimestamp();
    }
}
