<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditLog extends Model
{
    public $timestamps = false;

    /**
     * Audit entries are append-only. PostgreSQL also enforces this at the
     * database layer; these model events protect normal Eloquent writes.
     */
    protected static function booted(): void
    {
        static::updating(static function (AuditLog $auditLog): void {
            throw new \LogicException('Audit logs are immutable.');
        });

        static::deleting(static function (AuditLog $auditLog): void {
            throw new \LogicException('Audit logs are immutable.');
        });
    }

    protected $fillable = [
        'user_id',
        'action',
        'entity_type',
        'entity_id',
        'metadata',
        'created_at',
    ];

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