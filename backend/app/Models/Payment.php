<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    /**
     * Financial and stock receipt records are immutable source documents.
     * Corrections must use compensating records, never rewrite history.
     */
    protected static function booted(): void
    {
        static::updating(static function (Payment $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });

        static::deleting(static function (Payment $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });
    }

    /**
     * Cash tender and internal verifier identifiers are private by default.
     * Owner-facing transaction responses explicitly reveal these attributes.
     */
    protected $hidden = [
        'cash_received',
        'change_amount',
        'verified_by',
    ];

    protected $fillable = [
        'transaction_id',
        'verified_by',
        'method',
        'amount',
        'cash_received',
        'change_amount',
        'reference_number',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'cash_received' => 'integer',
            'change_amount' => 'integer',
            'paid_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }
}