<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockReceiptItem extends Model
{
    /**
     * Financial and stock receipt records are immutable source documents.
     * Corrections must use compensating records, never rewrite history.
     */
    protected static function booted(): void
    {
        static::updating(static function (StockReceiptItem $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });

        static::deleting(static function (StockReceiptItem $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });
    }

    protected $fillable = [
        'stock_receipt_id',
        'ingredient_id',
        'stock_movement_id',
        'purchase_order_item_id',
        'ingredient_name_snapshot',
        'unit_snapshot',
        'quantity',
        'unit_cost',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function receipt(): BelongsTo
    {
        return $this->belongsTo(StockReceipt::class, 'stock_receipt_id');
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function purchaseOrderItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderItem::class);
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
