<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Marks a person took off a result, with the reason. One taken back is kept, but no longer counts.
 * Made and taken back only through App\Services\ScoreDeductions, which works the result out again.
 */
class ResultDeduction extends Model
{
    /** Who took the marks off: the capacity they acted in. */
    public const MADE_AS = ['exam_office' => 'Exam office', 'staff' => 'Given the right to take marks off'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['marks' => 'decimal:2', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<Result, $this> */
    public function result(): BelongsTo
    {
        return $this->belongsTo(Result::class);
    }

    /** @return BelongsTo<User, $this> */
    public function madeBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'made_by');
    }

    /** @return BelongsTo<User, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Only the deductions that count. */
    public function scopeInForce(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function madeAsLabel(): string
    {
        return self::MADE_AS[$this->made_as] ?? $this->made_as;
    }
}
