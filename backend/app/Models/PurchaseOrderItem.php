<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\StockQuantity;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrderItem extends Model
{
    /**
     * Draft line items are replaceable only while their parent is DRAFT.
     * After approval, only a monotonic receiving counter may change.
     */
    protected static function booted(): void
    {
        static::creating(static function (PurchaseOrderItem $item): void {
            $parentStatus = PurchaseOrder::query()
                ->whereKey($item->purchase_order_id)
                ->value('status');

            $initialReceivedQuantity = StockQuantity::parse(
                (string) ($item->received_quantity ?? '0.000')
            );

            if ($parentStatus !== 'DRAFT') {
                throw new \LogicException('Purchase order lines can only be added to a draft.');
            }

            if ($initialReceivedQuantity !== 0) {
                throw new \LogicException('Purchase order lines must start with zero received quantity.');
            }
        });

        static::updating(static function (PurchaseOrderItem $item): void {
            $parentStatus = PurchaseOrder::query()
                ->whereKey($item->purchase_order_id)
                ->value('status');

            if (!in_array($parentStatus, ['APPROVED', 'PARTIALLY_RECEIVED'], true)) {
                throw new \LogicException('Purchase order line items are immutable outside approved receiving.');
            }

            $unexpected = array_diff(
                array_keys($item->getDirty()),
                ['received_quantity', 'updated_at']
            );

            $ordered = StockQuantity::parse(
                (string) $item->getRawOriginal('ordered_quantity')
            );
            $previousReceived = StockQuantity::parse(
                (string) $item->getRawOriginal('received_quantity')
            );
            $nextReceived = StockQuantity::parse((string) $item->received_quantity);

            if (
                $unexpected !== []
                || $ordered === null
                || $previousReceived === null
                || $nextReceived === null
                || $nextReceived < $previousReceived
                || $nextReceived > $ordered
            ) {
                throw new \LogicException('Purchase order line snapshots are immutable and received quantity cannot decrease.');
            }
        });

        static::deleting(static function (PurchaseOrderItem $item): void {
            $parentStatus = PurchaseOrder::query()
                ->whereKey($item->purchase_order_id)
                ->value('status');

            if ($parentStatus !== 'DRAFT') {
                throw new \LogicException('Approved or received purchase order line items cannot be deleted.');
            }
        });
    }

    protected $fillable = [
        'purchase_order_id',
        'ingredient_id',
        'ingredient_name_snapshot',
        'unit_snapshot',
        'ordered_quantity',
        'received_quantity',
        'unit_cost',
        'line_total',
    ];

    protected function casts(): array
    {
        return [
            'ordered_quantity' => 'decimal:3',
            'received_quantity' => 'decimal:3',
            'unit_cost' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function stockReceiptItems(): HasMany
    {
        return $this->hasMany(StockReceiptItem::class);
    }
}
