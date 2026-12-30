<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** An exam sent to an exam-hall server. While it is open, the exam is locked on this site. */
class HallTransfer extends Model
{
    /** Letters and digits that cannot be mistaken for each other when read out or typed. */
    private const KEY_ALPHABET = 'ACDEFGHJKMNPQRTUVWXY34679';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'hall_key' => 'encrypted',
            'sent_at' => 'datetime',
            'returned_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** A new hall key: five groups of four, such as K7QM-2XWD-9HPA-T4NC-F3EY (about 93 bits). */
    public static function newKey(): string
    {
        $characters = collect(range(1, 20))->map(fn () => self::KEY_ALPHABET[random_int(0, strlen(self::KEY_ALPHABET) - 1)])->implode('');

        return implode('-', str_split($characters, 4));
    }

    /** Typed keys may have spaces, small letters or no dashes. */
    public static function normaliseKey(string $typed): string
    {
        $characters = preg_replace('/[^A-Z0-9]/', '', Str::upper($typed));

        return implode('-', str_split($characters, 4));
    }

    /** @param  Builder<self>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('returned_at')->whereNull('cancelled_at');
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
