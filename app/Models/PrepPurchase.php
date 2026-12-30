<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A student paying for a package on Paystack, or trying to. Once paid it holds the code made for them. */
class PrepPurchase extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['amount_kobo' => 'integer', 'paid_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(PrepStudent::class, 'prep_student_id');
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(PrepPackage::class, 'prep_package_id');
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(PrepCode::class, 'prep_code_id');
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function amountLabel(): string
    {
        return '₦'.number_format($this->amount_kobo / 100);
    }
}
