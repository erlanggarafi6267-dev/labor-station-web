<?php

namespace Tests\Feature;

use App\Models\TransactionIngredientRestoration;
use App\Models\TransactionIngredientUsage;
use App\Models\TransactionInventoryConsumption;
use App\Models\TransactionInventoryRestoration;
use App\Models\TransactionStockUsage;
use App\Models\TransactionStockUsageItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryUsageLedgerImmutableTest extends TestCase
{
    use RefreshDatabase;

    public function test_inventory_usage_and_restoration_ledger_models_are_append_only(): void
    {
        $models = [
            TransactionInventoryConsumption::class,
            TransactionIngredientUsage::class,
            TransactionInventoryRestoration::class,
            TransactionIngredientRestoration::class,
            TransactionStockUsage::class,
            TransactionStockUsageItem::class,
            Payment::class,
            Refund::class,
            StockReceipt::class,
            StockReceiptItem::class,
        ];

        foreach ($models as $modelClass) {
            $record = new $modelClass();
            $record->exists = true;

            try {
                $record->forceFill(['updated_at' => now()])->save();
                $this->fail($modelClass . ' accepted an update.');
            } catch (\LogicException $exception) {
                $this->assertSame(
                    in_array($modelClass, [Payment::class, Refund::class, StockReceipt::class, StockReceiptItem::class], true)
                        ? 'Financial and stock receipt records are immutable.'
                        : 'Inventory usage ledger records are immutable.',
                    $exception->getMessage()
                );
            }

            try {
                $record->delete();
                $this->fail($modelClass . ' accepted a delete.');
            } catch (\LogicException $exception) {
                $this->assertSame(
                    in_array($modelClass, [Payment::class, Refund::class, StockReceipt::class, StockReceiptItem::class], true)
                        ? 'Financial and stock receipt records are immutable.'
                        : 'Inventory usage ledger records are immutable.',
                    $exception->getMessage()
                );
            }
        }
    }
}
