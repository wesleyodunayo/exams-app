<?php

namespace App\Http\Middleware;

use App\Support\StaffTwoStep;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed-in staff must have an active account, and must set their own password
 * before doing anything else if an admin created the account or reset the password. With two-step
 * sign-in, nothing opens before the code from their phone, and a super admin must set it up.
 */
class EnsureStaffAccountReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors(['email' => 'This account has been deactivated.']);
        }

        // The code first: a temporary password alone gets nobody past it
        if ($user && StaffTwoStep::isWaitingFor($request, $user) && ! $request->routeIs('two-step.challenge', 'two-step.verify', 'logout')) {
            return redirect()->guest(route('two-step.challenge'));
        }

        if ($user && $user->must_change_password && ! $request->routeIs('account.password.*', 'logout')) {
            return redirect()->route('account.password.edit');
        }

        if ($user && ! $user->hasTwoFactor() && ! $request->routeIs('two-step.*', 'account.password.*', 'logout') && $user->mustHaveTwoFactor()) {
            return redirect()->guest(route('two-step.setup'));
        }

        return $next($request);
    }
}
