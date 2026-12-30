<?php

namespace App\Models;

use App\Support\CandidateResults;
use App\Support\OrgType;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A request to check a result (a "remark"). It never changes what a candidate answered. */
class Appeal extends Model
{
    public const CATEGORIES = [
        'answer_key' => 'A question seems to have the wrong answer key',
        'time_lost' => 'I lost time to a power or network problem',
        'answers_wrong' => 'My saved answers do not look like what I chose',
        'flag' => 'Something was flagged against me during the exam',
        'other' => 'Something else',
    ];

    public const OUTCOMES = [
        'result_corrected' => 'Result corrected',
        'result_stands' => 'Result stands',
        'other_action' => 'Other action taken',
    ];

    public const STATUSES = ['open' => 'To do', 'in_review' => 'Being checked', 'decided' => 'Decided'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'result_before' => 'array',
            'result_after' => 'array',
            'review_started_at' => 'datetime',
            'decided_at' => 'datetime',
            'submitted_at' => 'datetime',
        ];
    }

    // ---- Relationships

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(ExamRegistration::class, 'exam_registration_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function raiser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'raised_by');
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(AnswerKeyCorrection::class);
    }

    // ---- Wording and state

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst(str_replace('_', ' ', $this->category));
    }

    public function outcomeLabel(): ?string
    {
        return $this->outcome ? (self::OUTCOMES[$this->outcome] ?? $this->outcome) : null;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->status] ?? $this->status;
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    public function isInReview(): bool
    {
        return $this->status === 'in_review';
    }

    public function isDecided(): bool
    {
        return $this->status === 'decided';
    }

    public function scopeToDo(Builder $query): Builder
    {
        return $query->whereIn('status', ['open', 'in_review']);
    }

    /** How many requests are waiting for the exam office, for the badge in the menu. */
    public static function waitingCount(): int
    {
        return static::toDo()->count();
    }

    // ---- Who may ask

    /**
     * Why a request cannot be made for this result right now, or null if it can.
     * The exam office passes $byOffice = true: it can log a request after the window or past the
     * maximum, but never while another one is still open or being checked.
     */
    public static function blockedReason(Result $result, bool $byOffice = false): ?string
    {
        $registrationId = $result->exam_registration_id;

        if (static::where('exam_registration_id', $registrationId)->toDo()->exists()) {
            return 'A request for this result is already being dealt with.';
        }

        if ($byOffice) {
            return null;
        }

        $visible = CandidateResults::forRegistrations([$registrationId])->contains(fn (Result $r) => $r->id === $result->id);
        if (! $visible) {
            return 'This result is not open to '.OrgType::people().', so it cannot be questioned yet.';
        }

        $window = Settings::int('appeals.window_days');
        if ($window === 0) {
            return 'Online requests are switched off. Please speak to the exam office.';
        }

        $released = $result->exam->results_released_at;
        if (now()->gt($released->copy()->addDays($window))) {
            return "The {$window}-day period for asking for a remark has ended. Please speak to the exam office.";
        }

        if (static::where('exam_registration_id', $registrationId)->count() >= Settings::int('appeals.max_per_exam')) {
            return 'You have already used the number of requests allowed for this exam.';
        }

        return null;
    }

    /** The latest request on a result's registration, for showing its status or decision on the result card. */
    public static function latestFor(int $registrationId): ?self
    {
        return static::where('exam_registration_id', $registrationId)->latest('id')->first();
    }
}
