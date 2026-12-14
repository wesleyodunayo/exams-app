<?php

namespace App\Models;

use App\Support\Audit;
use App\Support\AuditCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffLog extends Model
{
    /** Stamped by the app, so the time is in the app's timezone like every other record (the database clock is UTC). */
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function target(): BelongsTo
    {
        return $this->belongsTo(User::class, 'target_id');
    }

    public static function record(?int $targetId, string $action, ?string $detail = null): void
    {
        static::create(['actor_id' => auth()->id(), 'target_id' => $targetId, 'action' => $action, 'detail' => $detail]);

        Audit::record('staff.'.$action, 'accounts', AuditCatalog::staff($action).($detail ? ' · '.$detail : ''), [
            'subject_type' => $targetId ? 'user' : null,
            'subject_id' => $targetId,
            'subject_label' => $targetId ? User::whereKey($targetId)->value('name') : null,
        ]);
    }
}
