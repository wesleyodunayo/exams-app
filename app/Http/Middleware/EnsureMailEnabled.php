<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MailGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops requests to any route that needs email while email is switched off,
 * so nobody hits a timeout or a 500 error.
 *
 * Each area goes to a page that is never gated itself. Sending people "back" could
 * bounce them between two gated pages, for example from the code form to the code form.
 */
class EnsureMailEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (MailGate::enabled()) {
            return $next($request);
        }

        $route = (string) $request->route()?->getName();

        if (str_starts_with($route, 'myresults.')) {
            return redirect()->route('myresults.request')
                ->with('status', 'Emailed codes are not available right now. If you lost your PIN, please contact the exam office.');
        }

        if (str_starts_with($route, 'prep.')) {
            return redirect()->route('prep.login')
                ->with('status', 'We cannot send emails right now. Ask the centre that gave you your code to set a new password.');
        }

        if (str_starts_with($route, 'intern.')) {
            return redirect()->route('intern.verify')
                ->with('status', 'We cannot send emails right now. The exam office will confirm your email address for you.');
        }

        return redirect()->back(fallback: route('results.index'))
            ->with('error', 'Email is switched off. Turn on "Send emails from the system" in System settings once a sending domain is set up.');
    }
}
