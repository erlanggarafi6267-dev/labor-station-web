<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockReceipt extends Model
{
    /**
     * Financial and stock receipt records are immutable source documents.
     * Corrections must use compensating records, never rewrite history.
     */
    protected static function booted(): void
    {
        static::updating(static function (StockReceipt $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });

        static::deleting(static function (StockReceipt $record): void {
            throw new \LogicException('Financial and stock receipt records are immutable.');
        });
    }

    protected $fillable = [
        'receipt_number',
        'idempotency_key',
        'request_hash',
        'supplier_id',
        'purchase_order_id',
        'supplier_name',
        'supplier_key',
        'supplier_invoice_number',
        'received_by',
        'received_at',
        'total_amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'total_amount' => 'decimal:2',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockReceiptItem::class);
    }
}
