<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    /**
     * Financial and stock receipt records are immutable source documents.
     * Corrections must use compensating records, never rewrite history.
     */
    protected static function booted(): void
    {
        static::updating(static function (Refund $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });

        static::deleting(static function (Refund $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });
    }

    protected $fillable = [
        'transaction_id',
        'processed_by',
        'amount',
        'method',
        'reason',
        'refunded_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'refunded_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }
}
