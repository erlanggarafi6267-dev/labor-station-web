<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionStockUsageItem extends Model
{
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