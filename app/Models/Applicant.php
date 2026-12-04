<?php

namespace App\Models;

use App\Mail\ApplicantOtpMail;
use App\Support\DocumentStorage;
use App\Support\Settings;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/**
 * An intern applicant. Signs in to the intern portal with email and password;
 * on exam day signs in with the application number and PIN like any candidate.
 */
class Applicant extends Authenticatable
{
    use SoftDeletes;

    public const STATUS_LABELS = [
        'draft' => 'Draft',
        'submitted' => 'Submitted for review',
        'returned' => 'Returned for correction',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    public static function otpMinutes(): int
    {
        return Settings::int('intern.otp_minutes');
    }

    public static function otpMaxAttempts(): int
    {
        return Settings::int('intern.otp_max_attempts');
    }

    public static function otpResendSeconds(): int
    {
        return Settings::int('intern.otp_resend_seconds');
    }

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token', 'email_otp_hash', 'active_session_token_hash'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'documents_verified_at' => 'datetime',
            'discipline_locked_at' => 'datetime',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'email_otp_sent_at' => 'datetime',
            'email_otp_expires_at' => 'datetime',
        ];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn () => trim($this->first_name.' '.$this->surname));
    }

    // ---- Relationships ----

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class, 'exam_category_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function registrations(): HasMany
    {
        return $this->hasMany(ExamRegistration::class, 'candidate_id')->where('candidate_type', 'applicant');
    }

    // ---- Status ----

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->email_verified_at !== null;
    }

    /** The profile can be changed only before review, or after it was returned, and only while the intake is open. */
    public function canEditProfile(): bool
    {
        return in_array($this->status, ['draft', 'returned'], true) && (bool) $this->intake?->isOpen();
    }

    /** The most credentials and supporting documents one applicant may upload. */
    public const MAX_DOCUMENTS = 8;

    public function documents(): HasMany
    {
        return $this->hasMany(ApplicantDocument::class)->orderBy('id');
    }

    /** How many documents the applicant must upload before they can submit (a system setting). */
    public static function minDocuments(): int
    {
        return Settings::int('intern.min_documents');
    }

    /** Only files still in storage count: on a host that wipes its disk, a record can outlive its file. */
    public function profileIsComplete(): bool
    {
        return $this->exam_category_id && $this->phone && $this->passportIsStored()
            && $this->documents->filter->isStored()->count() >= self::minDocuments();
    }

    public function passportIsStored(): bool
    {
        return filled($this->passport_path) && DocumentStorage::disk()->exists($this->passport_path);
    }

    /**
     * Forget files whose records survived but whose contents did not, so the applicant is asked for them again.
     *
     * @return list<string> what was lost, named as the applicant knows it
     */
    public function clearLostFiles(): array
    {
        $lost = [];

        if (filled($this->passport_path) && ! $this->passportIsStored()) {
            $this->forceFill(['passport_path' => null, 'passport_size_bytes' => 0])->save();
            $lost[] = 'Passport photograph';
        }

        foreach ($this->documents as $document) {
            if (! $document->isStored()) {
                $lost[] = $document->displayName();
                $document->delete();
            }
        }

        if ($lost !== []) {
            $this->unsetRelation('documents');
        }

        return $lost;
    }

    // ---- Application number ----

    /** For example INT/2027/0001. Stored in upper case, as the candidate login expects. */
    public static function nextApplicationNumber(Intake $intake): string
    {
        $prefix = 'INT/'.$intake->year.'/';

        $last = static::withTrashed()
            ->where('application_number', 'like', $prefix.'%')
            ->orderByDesc('application_number')
            ->value('application_number');

        $next = $last ? ((int) substr($last, strlen($prefix))) + 1 : 1;

        return $prefix.str_pad((string) $next, 4, '0', STR_PAD_LEFT);
    }

    // ---- Email one-time code ----

    /** Create a new code, store only its hash, and email it. */
    public function sendEmailOtp(): void
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        $this->forceFill([
            'email_otp_hash' => Hash::make($code),
            'email_otp_sent_at' => now(),
            'email_otp_expires_at' => now()->addMinutes(self::otpMinutes()),
            'email_otp_attempts' => 0,
        ])->save();

        Mail::to($this->email)->send(new ApplicantOtpMail($this->first_name, $code, self::otpMinutes()));
    }

    public function canResendEmailOtp(): bool
    {
        return ! $this->email_otp_sent_at
            || $this->email_otp_sent_at->copy()->addSeconds(self::otpResendSeconds())->isPast();
    }

    public function resendWaitSeconds(): int
    {
        return $this->email_otp_sent_at
            ? max(0, (int) now()->diffInSeconds($this->email_otp_sent_at->copy()->addSeconds(self::otpResendSeconds()), false))
            : 0;
    }

    /**
     * @return 'ok'|'wrong'|'expired'|'locked'
     */
    public function verifyEmailOtp(string $code): string
    {
        if (! $this->email_otp_hash || ! $this->email_otp_expires_at || $this->email_otp_expires_at->isPast()) {
            return 'expired';
        }

        if ($this->email_otp_attempts >= self::otpMaxAttempts()) {
            return 'locked';
        }

        if (! Hash::check($code, $this->email_otp_hash)) {
            $this->increment('email_otp_attempts');

            return $this->email_otp_attempts >= self::otpMaxAttempts() ? 'locked' : 'wrong';
        }

        $this->forceFill([
            'email_verified_at' => now(),
            'email_otp_hash' => null,
            'email_otp_expires_at' => null,
            'email_otp_attempts' => 0,
        ])->save();

        return 'ok';
    }
}
