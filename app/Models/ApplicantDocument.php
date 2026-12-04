<?php

namespace App\Models;

use App\Support\DocumentStorage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One credential or supporting document an intern applicant uploaded. Stored on the private disk. */
class ApplicantDocument extends Model
{
    protected $guarded = [];

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(Applicant::class);
    }

    /** What to call it on screen: the applicant's label, or the file name. */
    public function displayName(): string
    {
        return filled($this->label) ? $this->label : $this->original_name;
    }

    /** Whether the file itself is still in storage (the record can outlive it). Checked once per model. */
    public function isStored(): bool
    {
        return $this->storedCache ??= filled($this->path) && DocumentStorage::disk()->exists($this->path);
    }

    private ?bool $storedCache = null;

    public function isPdf(): bool
    {
        return str_ends_with(strtolower($this->path), '.pdf');
    }
}
