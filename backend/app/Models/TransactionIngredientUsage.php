<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionIngredientUsage extends Model
{
    protected $fillable = [
        'consumption_id',
        'transaction_item_id',
        'transaction_item_name_snapshot',
        'temperature_snapshot',
        'ingredient_id',
        'stock_movement_id',
        'quantity',
        'unit_snapshot',
        'unit_cost_snapshot_cents',
        'line_cost_snapshot_cents',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_cost_snapshot_cents' => 'integer',
            'line_cost_snapshot_cents' => 'integer',
        ];
    }

    public function consumption(): BelongsTo
    {
        return $this->belongsTo(TransactionInventoryConsumption::class, 'consumption_id');
    }

    public function transactionItem(): BelongsTo
    {
        return $this->belongsTo(TransactionItem::class);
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
