<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    /**
     * Supplier names appear on purchase-order history through the live
     * supplier relation. Once a PO is approved, keep that identity stable.
     */
    protected static function booted(): void
    {
        static::updating(static function (Supplier $supplier): void {
            if (
                $supplier->isDirty('name')
                && PurchaseOrder::query()
                    ->where('supplier_id', $supplier->id)
                    ->where('status', '<>', 'DRAFT')
                    ->exists()
            ) {
                throw new \LogicException('Supplier name cannot change after an approved purchase order exists.');
            }
        });
    }

    protected $fillable = [
        'name',
        'contact_person',
        'phone_e164',
        'email',
        'address',
        'notes',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function stockReceipts(): HasMany
    {
        return $this->hasMany(StockReceipt::class);
    }
}
