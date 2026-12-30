<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\AddOn;
use App\Support\AddOns;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Usage on a route: ->middleware('add-on:practice_tests'). Without the add-on, its pages do not exist.
 */
class EnsureAddOn
{
    public function handle(Request $request, Closure $next, string $addOn): Response
    {
        abort_unless(AddOns::has(AddOn::from($addOn)), 404);

        return $next($request);
    }
}
