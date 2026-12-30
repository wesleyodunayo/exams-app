<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One go at a practice test: its own draw of questions, the answers given, and the score once finished. */
class PrepAttempt extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'deadline_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(PrepStudent::class, 'prep_student_id');
    }

    public function test(): BelongsTo
    {
        return $this->belongsTo(PrepTest::class, 'prep_test_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(PrepAttemptQuestion::class)->orderBy('position');
    }

    public function isFinished(): bool
    {
        return $this->finished_at !== null;
    }

    public function isOutOfTime(): bool
    {
        return $this->deadline_at !== null && $this->deadline_at->isPast();
    }

    public function isStudy(): bool
    {
        return $this->mode === 'study';
    }

    public function percentage(): int
    {
        return $this->question_count > 0 ? (int) round($this->correct_count * 100 / $this->question_count) : 0;
    }
}
