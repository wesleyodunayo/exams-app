<?php

namespace App\Http\Middleware;

use App\Enums\StaffRight;
use App\Enums\StaffRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets in staff who have any one of the rights or roles named.
 *
 * Usage on a route: ->middleware(['auth', EnsureStaffRight::any(StaffRight::ManageExams, StaffRole::SuperAdmin)])
 */
class EnsureStaffRight
{
    public static function any(StaffRight|StaffRole ...$accepted): string
    {
        return self::class.':'.implode(',', array_map(fn (StaffRight|StaffRole $one) => $one->value, $accepted));
    }

    public function handle(Request $request, Closure $next, string ...$accepted): Response
    {
        $user = $request->user();

        foreach ($accepted as $value) {
            $right = StaffRight::tryFrom($value);

            if ($right ? $user?->hasRight($right) : $user?->hasStaffRole(StaffRole::from($value))) {
                return $next($request);
            }
        }

        abort(403, 'You do not have access to this page.');
    }
}
