<?php

namespace App\Models;

use Database\Factories\PrepCodeBatchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Access codes made together, to sell: each gives a number of days with every practice test, or with those chosen. */
class PrepCodeBatch extends Model
{
    /** @use HasFactory<PrepCodeBatchFactory> */
    use HasFactory;

    public const MOST_CODES = 1000;

    public const MOST_DAYS = 730;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['all_tests' => 'boolean', 'days' => 'integer'];
    }

    public function codes(): HasMany
    {
        return $this->hasMany(PrepCode::class);
    }

    public function tests(): BelongsToMany
    {
        return $this->belongsToMany(PrepTest::class, 'prep_code_batch_test');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Makes this many new codes for the batch, none the same as any code already made. */
    public function makeCodes(int $count): void
    {
        $made = [];

        while (count($made) < $count) {
            $wanted = array_unique(array_map(fn () => PrepCode::newCode(), range(1, $count - count($made))));
            $taken = PrepCode::whereIn('code', $wanted)->pluck('code')->all();
            foreach (array_diff($wanted, $taken, $made) as $code) {
                $made[] = $code;
            }
        }

        $now = now();
        foreach (array_chunk($made, 500) as $chunk) {
            PrepCode::insert(array_map(fn (string $code) => ['prep_code_batch_id' => $this->id, 'code' => $code, 'created_at' => $now, 'updated_at' => $now], $chunk));
        }
    }

    /** One new code in the batch, such as for a student who paid online. */
    public function makeCode(): PrepCode
    {
        do {
            $code = PrepCode::newCode();
        } while (PrepCode::where('code', $code)->exists());

        return $this->codes()->create(['code' => $code]);
    }

    public function coverLabel(): string
    {
        return $this->all_tests ? 'All practice tests' : $this->tests->pluck('title')->join(', ');
    }
}
