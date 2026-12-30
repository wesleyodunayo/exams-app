<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A student whose access staff turned off is signed out. Notes when each student was last seen. */
class EnsurePrepStudentActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $student = Auth::guard('prep')->user();

        if ($student && ! $student->is_active) {
            Auth::guard('prep')->logout();

            return redirect()->route('prep.login')->withErrors(['email' => 'Your access has been turned off. Speak to the centre that gave you your code.']);
        }

        if ($student && (! $student->last_seen_at || $student->last_seen_at->lt(now()->subMinutes(5)))) {
            $student->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
