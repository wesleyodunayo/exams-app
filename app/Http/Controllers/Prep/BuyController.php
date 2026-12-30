<?php

namespace App\Http\Controllers\Prep;

use App\Http\Controllers\Controller;
use App\Models\PrepPackage;
use App\Models\PrepPurchase;
use App\Services\PracticeSales;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** A student buys a package on Paystack's page, and comes back with access. */
class BuyController extends Controller
{
    public function __construct(private PracticeSales $sales) {}

    public function start(Request $request, PrepPackage $package): RedirectResponse
    {
        try {
            $started = $this->sales->start($request->user('prep'), $package, route('prep.buy.return'));
        } catch (RuntimeException $e) {
            return redirect()->route('prep.home')->with('error', $e->getMessage());
        }

        return redirect()->away($started['url']);
    }

    /** Paystack sends the student back here with the reference, paid or not. */
    public function return(Request $request): RedirectResponse
    {
        $purchase = PrepPurchase::where('reference', (string) $request->query('reference'))
            ->where('prep_student_id', $request->user('prep')->id)
            ->first();

        if (! $purchase) {
            return redirect()->route('prep.home')->with('error', 'That payment was not found.');
        }

        try {
            $purchase = $this->sales->check($purchase);
        } catch (RuntimeException) {
            return redirect()->route('prep.home')->with('status', 'We could not check your payment just now. If you paid, your access appears here within a few minutes.');
        }

        return match ($purchase->status) {
            'paid' => redirect()->route('prep.home')->with('status', 'Payment received: '.$purchase->package_name.'. Your access lasts until '.$purchase->code->access_ends_at->format('j M Y').'.'),
            'failed' => redirect()->route('prep.home')->with('error', 'The payment did not go through. Nothing was taken; you can try again.'),
            default => redirect()->route('prep.home')->with('status', 'Your payment is still being processed. Your access appears here once Paystack confirms it.'),
        };
    }
}
