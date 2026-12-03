<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionIngredientRestoration extends Model
{
    protected $fillable = [
        'restoration_id',
        'usage_id',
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

    public function restoration(): BelongsTo
    {
        return $this->belongsTo(TransactionInventoryRestoration::class, 'restoration_id');
    }

    public function usage(): BelongsTo
    {
        return $this->belongsTo(TransactionIngredientUsage::class, 'usage_id');
    }

    public function stockMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class);
    }
}
