<?php

namespace App\Models;

use App\Enums\AdminAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row of the admin action log (see App\Support\AdminAudit). Append-only:
 * there is no updated_at and nothing edits a row once written.
 */
class AdminActionLog extends Model
{
    protected $table = 'admin_actions';

    public const UPDATED_AT = null;

    protected $fillable = ['actor_id', 'action', 'subject_type', 'subject_id', 'meta', 'ip'];

    protected function casts(): array
    {
        return [
            'action' => AdminAction::class,
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }

    public function scopeForSubject(Builder $q, string $type, int $id): Builder
    {
        return $q->where('subject_type', $type)->where('subject_id', $id);
    }
}
