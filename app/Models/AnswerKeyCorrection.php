<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A corrected answer key for one question in one exam. The bank question itself is never touched. */
class AnswerKeyCorrection extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['old_option_ids' => 'array', 'new_option_ids' => 'array'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    public function appeal(): BelongsTo
    {
        return $this->belongsTo(Appeal::class);
    }

    public function correctedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }

    /**
     * The option ids that count as correct for this question in this exam: the newest correction
     * if there is one, otherwise the key in the bank. Always sorted, so lists compare directly.
     *
     * @return array<int, int>
     */
    public static function correctOptionIds(int $examId, int $questionId): array
    {
        $correction = static::where('exam_id', $examId)->where('question_id', $questionId)->latest('id')->first();

        $ids = $correction
            ? $correction->new_option_ids
            : QuestionOption::where('question_id', $questionId)->where('is_correct', true)->pluck('id')->all();

        return collect($ids)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }
}
