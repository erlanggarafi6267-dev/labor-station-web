<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionStockUsageItem extends Model
{
    /**
     * Inventory usage and restoration rows are immutable accounting facts.
     * Corrections must be represented by compensating ledger entries.
     */
    protected static function booted(): void
    {
        static::updating(static function (TransactionStockUsageItem $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });

        static::deleting(static function (TransactionStockUsageItem $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });
    }

    protected $fillable = [
        'transaction_stock_usage_id',
        'ingredient_id',
        'quantity',
        'stock_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
        ];
    }

    public function usage(): BelongsTo
    {
        return $this->belongsTo(TransactionStockUsage::class, 'transaction_stock_usage_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}