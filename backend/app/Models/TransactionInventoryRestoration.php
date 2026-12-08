<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransactionInventoryRestoration extends Model
{
    /**
     * Inventory usage and restoration rows are immutable accounting facts.
     * Corrections must be represented by compensating ledger entries.
     */
    protected static function booted(): void
    {
        static::updating(static function (TransactionInventoryRestoration $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });

        static::deleting(static function (TransactionInventoryRestoration $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });
    }

    protected $fillable = [
        'transaction_id',
        'refund_id',
        'restored_by',
        'restored_at',
    ];

    protected function casts(): array
    {
        return [
            'restored_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function restorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'restored_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(TransactionIngredientRestoration::class, 'restoration_id');
    }
}
