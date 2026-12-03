<?php declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MailGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops requests to any route that needs email while email is switched off,
 * so nobody hits a timeout or a 500 error.
 */
class EnsureMailEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! MailGate::enabled()) {
            $isStaff = (bool) $request->user();

            $message = $isStaff
                ? 'Email is switched off. Turn on "Send emails from the system" in System settings once a sending domain is set up.'
                : 'Emailed codes are not available right now. Please contact the exam office for your PIN.';

            return redirect()->back(fallback: $isStaff ? '/results' : '/my-results')
                ->with('status', $message);
        }

        return $next($request);
    }
}
