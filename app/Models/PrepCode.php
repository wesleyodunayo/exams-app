<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One access code a student types in to reach practice tests. */
class PrepCode extends Model
{
    /** Letters and digits that cannot be mistaken for one another: no 0, O, 1 or I. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['used_at' => 'datetime', 'access_ends_at' => 'datetime', 'withdrawn_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(PrepStudent::class, 'prep_student_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PrepCodeBatch::class, 'prep_code_batch_id');
    }

    /** Twelve characters in three groups, such as K7QM-2XPA-9DRT. */
    public static function newCode(): string
    {
        $characters = '';
        for ($i = 0; $i < 12; $i++) {
            $characters .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return implode('-', str_split($characters, 4));
    }

    public function state(): string
    {
        return match (true) {
            $this->used_at !== null => 'used',
            $this->withdrawn_at !== null => 'withdrawn',
            default => 'unused',
        };
    }
}
