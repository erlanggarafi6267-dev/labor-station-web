<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StockOpnameItem extends Model
{
    /**
     * Draft snapshot fields never change. Finalization may attach its
     * compensating stock movement and persist the calculated variance.
     */
    protected static function booted(): void
    {
        static::creating(static function (StockOpnameItem $item): void {
            $parentStatus = StockOpname::query()
                ->whereKey($item->stock_opname_id)
                ->value('status');

            if ($parentStatus !== 'DRAFT') {
                throw new \LogicException('Stock opname items can only be added to a draft.');
            }
        });

        static::updating(static function (StockOpnameItem $item): void {
            $parentStatus = StockOpname::query()
                ->whereKey($item->stock_opname_id)
                ->value('status');

            if ($parentStatus !== 'DRAFT') {
                throw new \LogicException('Finalized or cancelled stock opname items are immutable.');
            }

            $dirty = array_diff(
                array_keys($item->getDirty()),
                ['stock_movement_id', 'difference_quantity', 'updated_at']
            );

            if ($dirty !== []) {
                throw new \LogicException('Stock opname count snapshots are immutable.');
            }
        });

        static::deleting(static function (StockOpnameItem $item): void {
            throw new \LogicException('Stock opname items cannot be deleted.');
        });
    }

    protected $fillable = [
        'stock_opname_id',
        'ingredient_id',
        'ingredient_name_snapshot',
        'unit_snapshot',
        'system_quantity',
        'counted_quantity',
        'difference_quantity',
        'stock_movement_id',
    ];

    protected function casts(): array
    {
        return [
            'system_quantity' => 'decimal:3',
            'counted_quantity' => 'decimal:3',
            'difference_quantity' => 'decimal:3',
        ];
    }

    public function opname(): BelongsTo
    {
        return $this->belongsTo(StockOpname::class, 'stock_opname_id');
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
