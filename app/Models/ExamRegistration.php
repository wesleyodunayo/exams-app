<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;

/**
 * A candidate's registration for one exam. Candidates sign in to a registration
 * (exam number + PIN); there is no user account and no custom auth guard.
 */
class ExamRegistration extends Model
{
    /**
     * Bcrypt cost for PINs. Lower than for passwords: a 6-digit PIN is protected by the lockout and its
     * short life, not by a slow hash, and a whole hall signs in at once on a small server.
     * It matches the cost of the dummy hash in MyResultsController, so both checks take the same time.
     */
    public const PIN_HASH_ROUNDS = 10;

    protected $guarded = [];

    protected $hidden = ['pin_hash', 'active_session_token_hash'];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'admitted_at' => 'datetime',
            'pin_issued_at' => 'datetime',
            'pin_expires_at' => 'datetime',
            'locked_at' => 'datetime',
            'extra_time_multiplier' => 'decimal:2',
        ];
    }

    // ---- Relationships ----

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function examSession(): BelongsTo
    {
        return $this->belongsTo(ExamSession::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(Attempt::class, 'exam_registration_id');
    }

    public function eligibleList(): BelongsTo
    {
        return $this->belongsTo(EligibleList::class, 'eligible_list_id');
    }

    /** The staff candidate or applicant this registration belongs to. */
    protected function candidate(): Attribute
    {
        return Attribute::get(fn () => match ($this->candidate_type) {
            'staff' => StaffCandidate::find($this->candidate_id),
            'applicant' => Applicant::find($this->candidate_id),
            default => null,
        })->shouldCache();
    }

    // ---- Sign-in rules ----

    /**
     * The registration this exam number can sign in to right now:
     * admitted by an invigilator, and the sitting is open.
     */
    public static function findAdmittedFor(string $number): ?self
    {
        return static::query()
            ->whereNotNull('admitted_at')
            ->whereHas('examSession', fn ($q) => $q->where('status', '!=', 'closed')->where('starts_at', '<=', now()))
            // After the sitting ends, only someone who has already started can get back in to finish
            ->where(fn ($q) => $q
                ->whereHas('examSession', fn ($sitting) => $sitting->where('ends_at', '>=', now()))
                ->orWhereHas('attempts', fn ($attempt) => $attempt->where('status', 'in_progress')))
            ->where(function ($q) use ($number) {
                $q->where(fn ($q) => $q->where('candidate_type', 'staff')
                    ->whereIn('candidate_id', StaffCandidate::where('file_number', $number)->select('id')))
                    ->orWhere(fn ($q) => $q->where('candidate_type', 'applicant')
                        ->whereIn('candidate_id', Applicant::where('application_number', $number)->select('id')));
            })
            ->latest('id')
            ->first();
    }

    /** Checked on every request, so an invigilator can lock or withdraw a candidate mid-sitting. */
    public function canStillSignIn(): bool
    {
        if (! $this->admitted_at || $this->locked_at) {
            return false;
        }

        $sitting = $this->examSession;

        if (! $sitting || $sitting->status === 'closed' || $sitting->starts_at->gt(now())) {
            return false;
        }

        // Once the window has passed, only a candidate who is part-way through the exam may continue
        return $sitting->ends_at->gte(now())
            || $this->attempts()->where('status', 'in_progress')->exists();
    }

    /**
     * Registrations that belong to a file number (staff) or application number (interns) and still hold a PIN.
     *
     * @return Collection<int, static>
     */
    public static function withPinFor(string $number): Collection
    {
        $staff = StaffCandidate::where('file_number', $number)->pluck('id');
        $applicants = Applicant::where('application_number', $number)->pluck('id');

        return static::whereNotNull('pin_hash')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('candidate_type', 'staff')->whereIn('candidate_id', $staff))
            ->orWhere(fn ($w) => $w->where('candidate_type', 'applicant')->whereIn('candidate_id', $applicants)))
            ->get();
    }

    public function pinIsValid(string $pin): bool
    {
        if (! $this->pin_hash) {
            return false;
        }
        if ($this->pin_expires_at && $this->pin_expires_at->isPast()) {
            return false;
        }

        return Hash::check($pin, $this->pin_hash);
    }

    /** Returns true if this failure locked the account. */
    public function recordFailedPin(int $maxAttempts): bool
    {
        $this->increment('pin_failed_attempts');

        if ($this->pin_failed_attempts >= $maxAttempts) {
            $this->forceFill(['locked_at' => now()])->save();

            $candidate = $this->candidate;
            $label = $candidate?->file_number ?? $candidate?->application_number ?? ('#'.$this->id);
            Audit::record('candidate.locked', 'candidates', 'Account locked after wrong PINs · '.$label, [
                'actor' => null,
                'subject_type' => 'registration',
                'subject_id' => $this->id,
                'subject_label' => $label,
                'exam_id' => $this->exam_id,
                'meta' => ['failed_attempts' => $this->pin_failed_attempts],
            ]);

            return true;
        }

        return false;
    }

    public function resetPinAttempts(): void
    {
        $this->forceFill(['pin_failed_attempts' => 0])->save();
    }

    public function unlock(): void
    {
        $this->forceFill(['locked_at' => null, 'pin_failed_attempts' => 0])->save();
    }

    /**
     * Generate a random 6-digit PIN, store only its hash, and return the plain PIN
     * once so it can be printed on the slip at check-in.
     */
    public function issuePin(): string
    {
        $pin = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $this->forceFill([
            'pin_hash' => Hash::make($pin, ['rounds' => self::PIN_HASH_ROUNDS]),
            'pin_issued_at' => now(),
            'pin_expires_at' => $this->examSession?->ends_at?->copy()->addMinutes(Settings::int('exam.pin_grace_minutes')),
            'pin_failed_attempts' => 0,
            'locked_at' => null,
        ])->save();

        return $pin;
    }
}
