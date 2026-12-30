<?php

namespace App\Models;

use App\Mail\PrepPasswordResetMail;
use Database\Factories\PrepStudentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

/** A student of practice tests. Joins with an access code, then signs in with email and password. */
class PrepStudent extends Authenticatable
{
    /** @use HasFactory<PrepStudentFactory> */
    use HasFactory;

    protected $guarded = [];

    /** As the table has it, so a student just made is active before being read back */
    protected $attributes = ['is_active' => true];

    protected $hidden = ['password', 'remember_token', 'active_session_token_hash'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    /** Emails the link to choose a new password (Laravel's password broker calls this). */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $url = route('prep.password.reset', ['token' => $token, 'email' => $this->email]);

        Mail::to($this->email)->send(new PrepPasswordResetMail($this->name, $url, (int) config('auth.passwords.prep_students.expire')));
    }

    public function codes(): HasMany
    {
        return $this->hasMany(PrepCode::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(PrepPurchase::class);
    }

    public function attempts(): HasMany
    {
        return $this->hasMany(PrepAttempt::class);
    }

    /** When the last of their codes runs out, or null if they never had access. */
    public function accessEndsAt(): ?Carbon
    {
        $endsAt = $this->codes()->max('access_ends_at');

        return $endsAt ? Carbon::parse($endsAt) : null;
    }

    /** The published practice tests their codes open today. */
    public function tests(): Builder
    {
        $batches = PrepCodeBatch::with('tests:id')
            ->whereIn('id', $this->codes()->where('access_ends_at', '>', now())->select('prep_code_batch_id'))
            ->get();

        $tests = PrepTest::where('is_published', true);

        return $batches->contains('all_tests', true)
            ? $tests
            : $tests->whereIn('id', $batches->flatMap->tests->pluck('id')->unique()->values()->all());
    }

    public function canTake(PrepTest $test): bool
    {
        return $this->is_active && $this->tests()->whereKey($test->id)->exists();
    }
}
