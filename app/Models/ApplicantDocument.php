<?php

namespace App\Models;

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

    public function isPdf(): bool
    {
        return str_ends_with(strtolower($this->path), '.pdf');
    }
}
