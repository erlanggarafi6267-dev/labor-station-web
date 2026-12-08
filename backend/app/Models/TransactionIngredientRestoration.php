<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionIngredientRestoration extends Model
{
    /**
     * Inventory usage and restoration rows are immutable accounting facts.
     * Corrections must be represented by compensating ledger entries.
     */
    protected static function booted(): void
    {
        static::updating(static function (TransactionIngredientRestoration $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });

        static::deleting(static function (TransactionIngredientRestoration $record): void {
            throw new \\LogicException('Inventory usage ledger records are immutable.');
        });
    }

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
