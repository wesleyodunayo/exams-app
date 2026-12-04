<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * total_marks is the final score that ranks and pass/fail use. raw_marks is the score from the
 * answers alone; the only difference between them is a tab-away penalty that was not waived.
 */
class Result extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'passed' => 'boolean',
            'shortlisted' => 'boolean',
            'released_at' => 'datetime',
            'total_marks' => 'decimal:2',
            'raw_marks' => 'decimal:2',
            'penalty_marks' => 'decimal:2',
            'max_marks' => 'decimal:2',
            'percentage' => 'decimal:2',
            'penalty_rule' => 'array',
            'penalty_waived' => 'boolean',
            'penalty_waived_at' => 'datetime',
        ];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(ExamRegistration::class, 'exam_registration_id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(SectionResult::class);
    }

    public function penaltyWaivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'penalty_waived_by');
    }

    /** The score from the answers alone. Older rows without it had no penalty. */
    public function rawMarks(): float
    {
        return (float) ($this->raw_marks ?? $this->total_marks);
    }

    /** A tab-away penalty was worked out for this result (it may have been waived since). */
    public function hasPenalty(): bool
    {
        return (float) $this->penalty_marks > 0;
    }

    /** Marks actually taken off the total. */
    public function penaltyApplied(): float
    {
        return $this->hasPenalty() && ! $this->penalty_waived
            ? round($this->rawMarks() - (float) $this->total_marks, 2)
            : 0.0;
    }

    /** Why marks were taken, in words a candidate can follow. */
    public function penaltyReason(): string
    {
        $rule = $this->penalty_rule ?? [];
        $allowed = (int) ($rule['allowed_seconds'] ?? 0);
        $free = (int) ($rule['free_absences'] ?? 0);
        $each = (float) ($rule['marks_each'] ?? 0);
        $times = (int) $this->penalty_absences;
        $num = fn (float $n) => rtrim(rtrim(number_format($n, 2), '0'), '.');

        return 'You were away from the exam tab for longer than '.$allowed.' seconds '.$times.' time'.($times === 1 ? '' : 's').'. '
            .($free > 0 ? 'The first '.$free.' '.($free === 1 ? 'was' : 'were').' free. ' : '')
            .'Each one after that costs '.$num($each).' mark'.($each == 1 ? '' : 's').', up to '.$num((float) ($rule['cap'] ?? 0)).' marks in total.';
    }
}
