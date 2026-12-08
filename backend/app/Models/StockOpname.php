<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockOpname extends Model
{
    /**
     * A stock opname is an auditable lifecycle document. Only a DRAFT may
     * transition once to FINALIZED or CANCELLED; it is never deleted.
     */
    protected static function booted(): void
    {
        static::creating(static function (StockOpname $opname): void {
            if (
                $opname->status !== 'DRAFT'
                || $opname->finalized_at !== null
                || $opname->cancelled_at !== null
            ) {
                throw new \LogicException('Stock opname records must start as a draft without lifecycle timestamps.');
            }
        });

        static::updating(static function (StockOpname $opname): void {
            if ($opname->getOriginal('status') !== 'DRAFT') {
                throw new \LogicException('Finalized or cancelled stock opname records are immutable.');
            }

            $dirty = array_diff(
                array_keys($opname->getDirty()),
                ['status', 'finalized_at', 'cancelled_at', 'updated_at']
            );

            if ($dirty !== []) {
                throw new \LogicException('Stock opname identity and count snapshots are immutable.');
            }

            if (!in_array($opname->status, ['FINALIZED', 'CANCELLED'], true)) {
                throw new \LogicException('Stock opname drafts may only transition to FINALIZED or CANCELLED.');
            }
        });

        static::deleting(static function (StockOpname $opname): void {
            throw new \LogicException('Stock opname records cannot be deleted.');
        });
    }

    protected $fillable = [
        'opname_number',
        'idempotency_key',
        'request_hash',
        'status',
        'created_by',
        'notes',
        'counted_at',
        'finalized_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'counted_at' => 'datetime',
            'finalized_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockOpnameItem::class);
    }
}
