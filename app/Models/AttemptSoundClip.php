<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A short sound clip from a candidate's microphone, kept because there was talking or noise (App\Support\SoundClips). */
class AttemptSoundClip extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['taken_at' => 'datetime', 'size_bytes' => 'integer', 'seconds' => 'integer', 'loudness' => 'integer'];
    }

    /** @return BelongsTo<Attempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(Attempt::class);
    }
}
