<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Settings;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage on a route: ->middleware('feature:applicant_portal'). While the organisation has the feature
 * switched off, its pages do not exist.
 */
class EnsureFeatureOn
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        abort_unless(Settings::on('features.'.$feature), 404);

        return $next($request);
    }
}
