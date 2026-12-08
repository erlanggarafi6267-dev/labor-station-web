<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionItem extends Model
{
    /**
     * Sale-time item snapshots are immutable financial history.
     * Corrections must be recorded as compensating transactions.
     */
    protected static function booted(): void
    {
        static::updating(static function (TransactionItem $item): void {
            throw new \LogicException('Transaction item records are immutable.');
        });

        static::deleting(static function (TransactionItem $item): void {
            throw new \LogicException('Transaction item records are immutable.');
        });
    }

    protected $hidden = [
        'recipe_snapshot',
    ];

    protected $fillable = [
        'transaction_id',
        'product_id',
        'item_type',
        'temperature',
        'product_name_snapshot',
        'unit_price',
        'quantity',
        'subtotal',
        'recipe_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'integer',
            'quantity' => 'integer',
            'subtotal' => 'integer',
            'recipe_snapshot' => 'array',
        ];
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}