<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AttemptEvent extends Model
{
    /** Stamped by the app, so the time is in the app's timezone like every other record (the database clock is UTC). */
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['meta' => 'array', 'created_at' => 'datetime'];
    }
}
