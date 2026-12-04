<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class StockMovement extends Model
{
    /**
     * Stock movements are an append-only accounting ledger. Corrections must
     * be represented by a new compensating movement, never by rewriting history.
     */
    protected static function booted(): void
    {
        static::updating(static function (StockMovement $movement): void {
            throw new \LogicException('Stock movements are immutable.');
        });

        static::deleting(static function (StockMovement $movement): void {
            throw new \LogicException('Stock movements are immutable.');
        });
    }

    protected $fillable = [
        'ingredient_id',
        'transaction_id',
        'refund_id',
        'reverses_movement_id',
        'user_id',
        'type',
        'quantity',
        'stock_before',
        'stock_after',
        'reason',
        'movement_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'stock_before' => 'decimal:3',
            'stock_after' => 'decimal:3',
            'movement_at' => 'datetime',
        ];
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function refund(): BelongsTo
    {
        return $this->belongsTo(Refund::class);
    }

    public function reversedMovement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_movement_id');
    }

    public function transactionUsage(): HasOne
    {
        return $this->hasOne(TransactionIngredientUsage::class, 'stock_movement_id');
    }

    public function transactionRestoration(): HasOne
    {
        return $this->hasOne(TransactionIngredientRestoration::class, 'stock_movement_id');
    }
}
