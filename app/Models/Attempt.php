<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Attempt extends Model
{
    protected $guarded = [];

    protected $hidden = ['session_token_hash'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'deadline_at' => 'datetime',
            'current_position' => 'integer',
            'submitted_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_heartbeat_at' => 'datetime',
        ];
    }

    public function registration(): BelongsTo
    {
        return $this->belongsTo(ExamRegistration::class, 'exam_registration_id');
    }

    public function paper(): BelongsTo
    {
        return $this->belongsTo(ExamPaper::class, 'exam_paper_id');
    }

    public function questions(): HasMany
    {
        return $this->hasMany(AttemptQuestion::class)->orderBy('position');
    }

    /** @return HasMany<AttemptSnapshot, $this> */
    public function snapshots(): HasMany
    {
        return $this->hasMany(AttemptSnapshot::class);
    }

    /** @return HasMany<AttemptSoundClip, $this> */
    public function soundClips(): HasMany
    {
        return $this->hasMany(AttemptSoundClip::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(AttemptEvent::class);
    }

    public function result(): HasOne
    {
        return $this->hasOne(Result::class);
    }
}
