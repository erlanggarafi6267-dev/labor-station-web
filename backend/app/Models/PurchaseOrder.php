<?php

namespace App\Models;

use App\Support\StockQuantity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseOrder extends Model
{
    /**
     * A purchase order may be edited only while DRAFT. Approval, receiving,
     * and cancellation are controlled state transitions; terminal documents
     * are never rewritten or deleted.
     */
    protected static function booted(): void
    {
        static::creating(static function (PurchaseOrder $order): void {
            if (
                $order->status !== 'DRAFT'
                || $order->approved_by !== null
                || $order->approved_at !== null
                || $order->cancelled_by !== null
                || $order->cancelled_at !== null
            ) {
                throw new \LogicException('Purchase order records must start as a draft without lifecycle metadata.');
            }
        });

        static::updating(static function (PurchaseOrder $order): void {
            $oldStatus = (string) $order->getOriginal('status');
            $newStatus = (string) $order->status;
            $dirty = array_keys($order->getDirty());

            if ($oldStatus === 'DRAFT' && $newStatus === 'DRAFT') {
                $unexpected = array_diff(
                    $dirty,
                    ['supplier_id', 'ordered_at', 'expected_at', 'subtotal', 'notes', 'updated_at']
                );

                if (
                    $unexpected !== []
                    || $order->approved_by !== null
                    || $order->approved_at !== null
                    || $order->cancelled_by !== null
                    || $order->cancelled_at !== null
                ) {
                    throw new \LogicException('Draft purchase order identity and lifecycle metadata are immutable.');
                }

                return;
            }

            if ($oldStatus === 'DRAFT' && $newStatus === 'APPROVED') {
                $unexpected = array_diff(
                    $dirty,
                    ['status', 'approved_by', 'approved_at', 'updated_at']
                );

                if (
                    $unexpected !== []
                    || $order->approved_by === null
                    || $order->approved_at === null
                    || $order->cancelled_by !== null
                    || $order->cancelled_at !== null
                ) {
                    throw new \LogicException('Purchase order approval must preserve its draft snapshots and record an approver.');
                }

                $items = $order->items()->get([
                    'ordered_quantity',
                    'received_quantity',
                ]);

                if (
                    $items->isEmpty()
                    || $items->contains(
                        static fn (PurchaseOrderItem $item): bool =>
                            StockQuantity::parse((string) ($item->received_quantity ?? '0.000')) !== 0
                    )
                ) {
                    throw new \LogicException('Approved purchase order must have items and no received quantities.');
                }

                return;
            }

            if ($oldStatus === 'DRAFT' && $newStatus === 'CANCELLED') {
                $unexpected = array_diff(
                    $dirty,
                    ['status', 'cancelled_by', 'cancelled_at', 'updated_at']
                );

                if (
                    $unexpected !== []
                    || $order->cancelled_by === null
                    || $order->cancelled_at === null
                    || $order->approved_by !== null
                    || $order->approved_at !== null
                ) {
                    throw new \LogicException('Draft purchase order cancellation must preserve its snapshots and record a canceller.');
                }

                return;
            }

            if (in_array($oldStatus, ['APPROVED', 'PARTIALLY_RECEIVED'], true)) {
                $unexpected = array_diff(
                    $dirty,
                    ['status', 'cancelled_by', 'cancelled_at', 'updated_at']
                );

                $allowedTransitions = ['PARTIALLY_RECEIVED', 'RECEIVED', 'CANCELLED'];
                $validCancellation = $newStatus !== 'CANCELLED'
                    || ($order->cancelled_by !== null && $order->cancelled_at !== null);
                $validActiveState = $newStatus === 'CANCELLED'
                    || ($order->cancelled_by === null && $order->cancelled_at === null);

                if (
                    $unexpected !== []
                    || !in_array($newStatus, $allowedTransitions, true)
                    || $order->approved_by === null
                    || $order->approved_at === null
                    || !$validCancellation
                    || !$validActiveState
                ) {
                    throw new \LogicException('Approved purchase order snapshots are immutable outside the receiving and cancellation lifecycle.');
                }

                if (in_array($newStatus, ['PARTIALLY_RECEIVED', 'RECEIVED'], true)) {
                    $items = $order->items()->get([
                        'ordered_quantity',
                        'received_quantity',
                    ]);

                    $hasInvalidQuantity = $items->isEmpty()
                        || $items->contains(static function (PurchaseOrderItem $item): bool {
                            $ordered = StockQuantity::parse((string) $item->ordered_quantity);
                            $received = StockQuantity::parse((string) $item->received_quantity);

                            return $ordered === null
                                || $received === null
                                || $received < 0
                                || $received > $ordered;
                        });

                    $hasReceivedQuantity = $items->contains(static function (PurchaseOrderItem $item): bool {
                        $received = StockQuantity::parse((string) $item->received_quantity);

                        return $received !== null && $received > 0;
                    });

                    $hasOutstandingQuantity = $items->contains(static function (PurchaseOrderItem $item): bool {
                        $ordered = StockQuantity::parse((string) $item->ordered_quantity);
                        $received = StockQuantity::parse((string) $item->received_quantity);

                        return $ordered !== null
                            && $received !== null
                            && $received < $ordered;
                    });

                    if (
                        $hasInvalidQuantity
                        || ($newStatus === 'PARTIALLY_RECEIVED'
                            && (!$hasReceivedQuantity || !$hasOutstandingQuantity))
                        || ($newStatus === 'RECEIVED' && $hasOutstandingQuantity)
                    ) {
                        throw new \\LogicException(
                            $newStatus === 'PARTIALLY_RECEIVED'
                                ? 'Partially received purchase order must contain received and outstanding quantities.'
                                : 'Received purchase order must have every item fully received.'
                        );
                    }
                }

                return;
            }

            throw new \LogicException('Received or cancelled purchase order records are immutable.');
        });

        static::deleting(static function (PurchaseOrder $order): void {
            throw new \LogicException('Purchase order records cannot be deleted.');
        });
    }

    protected $fillable = [
        'po_number',
        'idempotency_key',
        'request_hash',
        'supplier_id',
        'status',
        'ordered_at',
        'expected_at',
        'subtotal',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'cancelled_by',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'ordered_at' => 'date',
            'expected_at' => 'date',
            'subtotal' => 'decimal:2',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseOrderItem::class);
    }

    public function stockReceipts(): HasMany
    {
        return $this->hasMany(StockReceipt::class);
    }
}
