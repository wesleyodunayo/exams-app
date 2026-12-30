<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuestionOption extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_correct' => 'boolean',
            'pin_last' => 'boolean',
        ];
    }

    /** The option's words, or what it is when it is a picture alone. */
    public function label(): string
    {
        return $this->body !== '' ? $this->body : 'Picture answer '.chr(64 + (int) $this->position);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }
}
