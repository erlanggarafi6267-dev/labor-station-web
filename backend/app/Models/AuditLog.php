<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $hidden = [
        'actor_user_id',
    ];

    protected $fillable = [
        'user_id',
        'actor_name',
        'action',
        'entity_type',
        'entity_id',
        'metadata',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::creating(static function (self $auditLog): void {
            if ($auditLog->user_id === null) {
                return;
            }

            // Keep immutable identity separately from the nullable user FK.
            if ($auditLog->actor_user_id === null) {
                $auditLog->actor_user_id = (int) $auditLog->user_id;
            }

            if ($auditLog->actor_name === null) {
                $auditLog->actor_name = User::query()
                    ->whereKey($auditLog->user_id)
                    ->value('name');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}