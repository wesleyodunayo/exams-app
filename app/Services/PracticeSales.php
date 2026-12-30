<?php

namespace App\Services;

use App\Enums\AddOn;
use App\Models\PrepPackage;
use App\Models\PrepPurchase;
use App\Models\PrepStudent;
use App\Support\AddOns;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Students buying practice test access on Paystack, paid on the organisation's own Paystack key. A paid
 * purchase becomes a code used for the student.
 */
class PracticeSales
{
    public function __construct(private Paystack $paystack, private PracticeTests $practice) {}

    /** Whether students can pay online. */
    public function isOpen(): bool
    {
        return AddOns::has(AddOn::PracticeTests) && Paystack::isConfigured();
    }

    /**
     * @return array{purchase: PrepPurchase, url: string} the purchase, and Paystack's page to pay on
     *
     * @throws RuntimeException when the package cannot be bought or Paystack cannot start the payment
     */
    public function start(PrepStudent $student, PrepPackage $package, string $returnUrl): array
    {
        if (! $this->isOpen() || ! $package->is_on_sale) {
            throw new RuntimeException('That cannot be bought online right now.');
        }

        $purchase = PrepPurchase::create([
            'prep_student_id' => $student->id,
            'prep_package_id' => $package->id,
            'package_name' => $package->name,
            'reference' => 'PREP-'.Str::upper(Str::random(20)),
            'amount_kobo' => $package->price_naira * 100,
        ]);

        try {
            $url = $this->paystack->initialize($student->email, $purchase->amount_kobo, $purchase->reference, $returnUrl, [
                'package' => $package->name,
            ]);
        } catch (RuntimeException $e) {
            $purchase->update(['status' => 'failed', 'note' => Str::limit($e->getMessage(), 250)]);

            throw $e;
        }

        return ['purchase' => $purchase, 'url' => $url];
    }

    /**
     * Ask Paystack how a purchase went, and settle it.
     *
     * @throws RuntimeException when Paystack cannot be asked
     */
    public function check(PrepPurchase $purchase): PrepPurchase
    {
        return $purchase->isPaid() ? $purchase : $this->settle($purchase, $this->paystack->verify($purchase->reference));
    }

    /**
     * Record what Paystack said. The full amount in naira gives the student the package's days, from now,
     * through a code made for them in the package's batch. Settling twice gives nothing more.
     *
     * @param  array{status: string, amount: int, currency: string, reference: string, id: ?string, channel: ?string}  $transaction
     */
    public function settle(PrepPurchase $purchase, array $transaction): PrepPurchase
    {
        return DB::transaction(function () use ($purchase, $transaction) {
            $purchase = PrepPurchase::whereKey($purchase->id)->lockForUpdate()->firstOrFail();

            if ($purchase->isPaid() || $transaction['reference'] !== $purchase->reference) {
                return $purchase;
            }

            if ($transaction['status'] !== 'success') {
                if (in_array($transaction['status'], ['failed', 'reversed'], true)) {
                    $purchase->update(['status' => 'failed', 'note' => 'Paystack: '.$transaction['status']]);
                }

                return $purchase;
            }

            if ($transaction['currency'] !== 'NGN' || $transaction['amount'] < $purchase->amount_kobo) {
                $purchase->update(['status' => 'failed', 'gateway_id' => $transaction['id'], 'note' => "Paid {$transaction['amount']} kobo in {$transaction['currency']}, not the {$purchase->amount_kobo} kobo asked: check with Paystack."]);

                return $purchase;
            }

            $package = $purchase->package()->with('tests', 'batch')->first();
            if (! $package) {
                $purchase->update(['status' => 'failed', 'gateway_id' => $transaction['id'], 'note' => 'Paid, but the package was deleted: give the student a code by hand.']);

                return $purchase;
            }

            $code = $package->currentBatch()->makeCode();
            $this->practice->redeem($purchase->student, $code->code);

            $purchase->update([
                'status' => 'paid',
                'prep_code_id' => $code->id,
                'gateway_id' => $transaction['id'],
                'channel' => $transaction['channel'],
                'paid_at' => now(),
                'note' => null,
            ]);

            return $purchase->fresh();
        });
    }
}
