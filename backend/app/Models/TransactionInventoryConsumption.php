<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TransactionInventoryConsumption extends Model
{
    /**
     * Inventory usage and restoration rows are immutable accounting facts.
     * Corrections must be represented by compensating ledger entries.
     */
    protected static function booted(): void
    {
        static::updating(static function (TransactionInventoryConsumption $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });

        static::deleting(static function (TransactionInventoryConsumption $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });
    }

    protected $fillable = [
        'transaction_id',
        'recorded_by',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function usages(): HasMany
    {
        return $this->hasMany(TransactionIngredientUsage::class, 'consumption_id');
    }
}
