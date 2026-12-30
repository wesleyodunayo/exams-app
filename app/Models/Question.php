<?php

namespace App\Models;

use App\Enums\AddOn;
use App\Support\AddOns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Question extends Model
{
    use SoftDeletes;

    public const TYPES = [
        'single_choice' => 'Single choice',
        'multi_select' => 'Multi-select',
        'true_false' => 'True / false',
    ];

    public const STATUSES = [
        'draft' => 'Draft',
        'in_review' => 'In review',
        'approved' => 'Approved',
        'retired' => 'Retired',
    ];

    /**
     * The exam bank, and the practice bank of the practice tests add-on. A question stays in the bank it
     * was written in: practice questions are never chosen or drawn for an exam (scopeForExams), and exam
     * questions never reach practice.
     */
    public const BANKS = [
        'exam' => 'Exam bank',
        'practice' => 'Practice bank',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'submitted_at' => 'datetime',
            'review_due_on' => 'date',
        ];
    }

    public function topic(): BelongsTo
    {
        return $this->belongsTo(Topic::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class, 'exam_category_id');
    }

    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('position');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function previousVersion(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_version_id');
    }

    public function nextVersion(): HasOne
    {
        return $this->hasOne(self::class, 'previous_version_id');
    }

    /** People who only write questions see their own; those who review them or manage the bank see all. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->seesAllQuestions() ? $query : $query->where('created_by', $user->id);
    }

    /** Only questions in the exam bank: every list or draw of questions for an exam starts here */
    public function scopeForExams(Builder $query): Builder
    {
        return $query->where('bank', 'exam');
    }

    public function scopeInBank(Builder $query, string $bank): Builder
    {
        return $query->where('bank', $bank);
    }

    public function isInPracticeBank(): bool
    {
        return $this->bank === 'practice';
    }

    /** The bank asked for, when the organisation may use it; otherwise the exam bank */
    public static function bankFrom(?string $asked): string
    {
        return $asked === 'practice' && AddOns::has(AddOn::PracticeTests) ? 'practice' : 'exam';
    }

    public function isReviewOverdue(): bool
    {
        return $this->status === 'approved' && $this->review_due_on && $this->review_due_on->isPast();
    }
}
