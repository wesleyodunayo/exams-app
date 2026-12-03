<?php declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MailGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMailEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! MailGate::enabled()) {
            return redirect('/my-results')->with(
                'status',
                'Emailed codes are not available right now. Please contact the exam office for your PIN.'
            );
        }

        return $next($request);
    }
}
