<?php

namespace App\Http\Middleware;

use App\Support\SingleDeviceSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureSingleDeviceSession
{
    public function handle(Request $request, Closure $next): Response
    {
        foreach (['web', 'applicant', 'prep'] as $guardName) {
            $guard = Auth::guard($guardName);
            $user = $guard->user();

            if (! $user) {
                continue;
            }

            $activeSessionTokenHash = $user->getAttribute('active_session_token_hash');
            $sessionToken = $request->session()->get(SingleDeviceSession::SESSION_KEY);

            if (! $activeSessionTokenHash) {
                continue;
            }

            if (is_string($sessionToken) && hash_equals($activeSessionTokenHash, SingleDeviceSession::hashToken($sessionToken))) {
                continue;
            }

            $guard->logout();

            if (! $request->routeIs(
                'login',
                'login.store',
                'intern.login',
                'intern.login.store',
                'intern.register',
                'intern.register.store',
                'candidate.login',
                'candidate.login.store',
                'prep.login',
                'prep.login.store',
                'prep.join',
                'prep.join.store',
            )) {
                return redirect()->route(['applicant' => 'intern.login', 'prep' => 'prep.login'][$guardName] ?? 'login');
            }

            break;
        }

        return $next($request);
    }
}
