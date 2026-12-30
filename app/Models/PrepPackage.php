<?php

namespace App\Models;

use Database\Factories\PrepPackageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Practice test access staff put on sale: a price, days of access, and every test or chosen ones. */
class PrepPackage extends Model
{
    /** @use HasFactory<PrepPackageFactory> */
    use HasFactory;

    public const MOST_NAIRA = 1_000_000;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['price_naira' => 'integer', 'days' => 'integer', 'all_tests' => 'boolean', 'is_on_sale' => 'boolean'];
    }

    public function tests(): BelongsToMany
    {
        return $this->belongsToMany(PrepTest::class, 'prep_package_test');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PrepCodeBatch::class, 'prep_code_batch_id');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(PrepPurchase::class);
    }

    public function priceLabel(): string
    {
        return '₦'.number_format($this->price_naira);
    }

    public function coverLabel(): string
    {
        return $this->all_tests ? 'All practice tests' : $this->tests->pluck('title')->join(', ');
    }

    /** The batch its codes go in: made the first time, and again after its days or tests change. */
    public function currentBatch(): PrepCodeBatch
    {
        if ($this->batch) {
            return $this->batch;
        }

        $batch = PrepCodeBatch::create(['name' => 'Sold online: '.$this->name, 'days' => $this->days, 'all_tests' => $this->all_tests]);
        $batch->tests()->sync($this->all_tests ? [] : $this->tests->pluck('id'));
        $this->forceFill(['prep_code_batch_id' => $batch->id])->save();

        return $this->setRelation('batch', $batch)->batch;
    }
}
