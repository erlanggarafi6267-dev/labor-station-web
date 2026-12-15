<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionStockUsage;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TransactionStockUsageController extends Controller
{
    private const MAX_STOCK_MILLI = 99999999999999;

    public function show(Request $request, string $id): JsonResponse
    {
        // Re-read the actor so a stale role relation cannot expose
        // internal stock usage after an owner role change.
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat melihat rincian pemakaian bahan.'
            );
        }

        $transaction = Transaction::query()->findOrFail($id);
        $usage = $transaction->stockUsage()->with([
            'recorder:id,name',
            'items.ingredient:id,name,unit',
            'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
        ])->first();

        return response()->json([
            'message' => 'Data pemakaian bahan berhasil diambil.',
            'data' => $usage ? $this->usagePayload($usage) : null,
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $this->authorizeOwnerRequest($request);

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.ingredient_id' => [
                'required',
                'integer',
                'distinct',
                'exists:ingredients,id',
            ],
            'items.*.quantity' => [
                'required',
                'numeric',
                'gt:0',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($this->toMilliUnits($value) === null) {
                        $fail('Jumlah bahan harus maksimal 11 digit sebelum koma dan 3 digit sesudah koma.');
                    }
                },
            ],
        ]);

        $actorId = (int) $request->user()->id;

        $usage = DB::transaction(function () use ($validated, $id, $actorId) {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if ($actor->role?->slug !== 'owner') {
                throw new AuthorizationException(
                    'Hanya Owner yang dapat mencatat pemakaian bahan.'
                );
            }

            $transaction = Transaction::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                $transaction->order_status !== 'COMPLETED' ||
                $transaction->payment_status !== 'PAID'
            ) {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Pemakaian bahan hanya dapat dicatat untuk pesanan COMPLETED dan pembayaran PAID.',
                    ],
                ]);
            }

            if ($transaction->refund()->exists()) {
                throw ValidationException::withMessages([
                    'transaction' => [
                        'Pemakaian bahan tidak dapat dicatat untuk transaksi yang sudah direfund.',
                    ],
                ]);
            }

            $payment = $transaction->payment()->first();

            $expectedMethod = $transaction->sales_channel === 'GRABFOOD'
                ? 'GRAB_PLATFORM'
                : null;

            if (
                !$payment ||
                (int) $payment->amount !== (int) $transaction->total ||
                ($expectedMethod !== null && $payment->method !== $expectedMethod) ||
                ($expectedMethod === null && !in_array(
                    $payment->method,
                    ['CASH', 'QRIS', 'TRANSFER'],
                    true
                ))
            ) {
                throw ValidationException::withMessages([
                    'payment' => [
                        'Catatan pembayaran yang valid tidak ditemukan.',
                    ],
                ]);
            }

            if ($transaction->inventoryConsumption()->exists()) {
                abort(409, 'Pemakaian stok transaksi sudah dicatat melalui alur konsumsi inventaris baru.');
            }

            if ($transaction->stockUsage()->exists()) {
                throw ValidationException::withMessages([
                    'items' => [
                        'Pemakaian bahan untuk invoice ini sudah dicatat dan tidak dapat diubah.',
                    ],
                ]);
            }

            $quantities = [];
            foreach ($validated['items'] as $item) {
                $quantity = $this->toMilliUnits($item['quantity']);

                if ($quantity === null || $quantity <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Jumlah bahan tidak valid.'],
                    ]);
                }

                $quantities[(int) $item['ingredient_id']] = $quantity;
            }

            ksort($quantities, SORT_NUMERIC);

            $ingredients = Ingredient::query()
                ->whereIn('id', array_keys($quantities))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($ingredients->count() !== count($quantities)) {
                throw ValidationException::withMessages([
                    'items' => ['Satu atau lebih bahan tidak ditemukan.'],
                ]);
            }

            foreach ($quantities as $ingredientId => $quantity) {
                $ingredient = $ingredients->get($ingredientId);

                if (!$ingredient->is_active) {
                    throw ValidationException::withMessages([
                        'items' => ["Bahan {$ingredient->name} sudah tidak aktif."],
                    ]);
                }

                $currentStock = $this->toMilliUnits($ingredient->current_stock);

                if ($currentStock === null || $quantity > $currentStock) {
                    throw ValidationException::withMessages([
                        'items' => ["Stok {$ingredient->name} tidak mencukupi."],
                    ]);
                }
            }

            $usage = TransactionStockUsage::create([
                'transaction_id' => $transaction->id,
                'recorded_by' => $actor->id,
                'recorded_at' => now(),
            ]);

            foreach ($quantities as $ingredientId => $quantity) {
                $ingredient = $ingredients->get($ingredientId);
                $before = $this->toMilliUnits($ingredient->current_stock);
                $after = $before - $quantity;
                $quantityFormatted = $this->formatMilliUnits($quantity);
                $beforeFormatted = $this->formatMilliUnits($before);
                $afterFormatted = $this->formatMilliUnits($after);

                $ingredient->update([
                    'current_stock' => $afterFormatted,
                ]);

                $movement = StockMovement::create([
                    'ingredient_id' => $ingredient->id,
                    'transaction_id' => $transaction->id,
                    'user_id' => $actor->id,
                    'type' => 'OUT',
                    'quantity' => $quantityFormatted,
                    'stock_before' => $beforeFormatted,
                    'stock_after' => $afterFormatted,
                    'reason' => 'Pemakaian bahan invoice ' . $transaction->invoice_number,
                    'movement_at' => now(),
                ]);

                $usage->items()->create([
                    'ingredient_id' => $ingredient->id,
                    'quantity' => $quantityFormatted,
                    'stock_movement_id' => $movement->id,
                ]);
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'TRANSACTION_STOCK_USAGE_RECORDED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'usage_id' => $usage->id,
                    'item_count' => count($quantities),
                ],
                'created_at' => now(),
            ]);

            return $usage;
        });

        $usage->load([
            'recorder:id,name',
            'items.ingredient:id,name,unit',
            'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
        ]);

        return response()->json([
            'message' => 'Pemakaian bahan berhasil dicatat.',
            'data' => $this->usagePayload($usage),
        ], 201);
    }


    /**
     * Stable public contract for legacy stock usage; never serialize Eloquent relations directly.
     *
     * @return array<string, mixed>
     */
    private function usagePayload(TransactionStockUsage $usage): array
    {
        return [
            'id' => $usage->id,
            'recorded_at' => $usage->recorded_at?->toIso8601String(),
            'recorder' => $usage->relationLoaded('recorder') && $usage->recorder ? [
                'id' => $usage->recorder->id,
                'name' => $usage->recorder->name,
            ] : null,
            'items' => $usage->relationLoaded('items')
                ? $usage->items->map(fn ($item): array => [
                    'id' => $item->id,
                    'ingredient_id' => $item->ingredient_id,
                    'ingredient' => $item->relationLoaded('ingredient') && $item->ingredient ? [
                        'id' => $item->ingredient->id,
                        'name' => $item->ingredient->name,
                        'unit' => $item->ingredient->unit,
                    ] : null,
                    'quantity' => $item->quantity,
                    'stock_movement' => $item->relationLoaded('stockMovement') && $item->stockMovement ? [
                        'id' => $item->stockMovement->id,
                        'type' => $item->stockMovement->type,
                        'quantity' => $item->stockMovement->quantity,
                        'stock_before' => $item->stockMovement->stock_before,
                        'stock_after' => $item->stockMovement->stock_after,
                        'movement_at' => $item->stockMovement->movement_at?->toIso8601String(),
                    ] : null,
                ])->values()->all()
                : [],
        ];
    }

    private function authorizeOwnerRequest(Request $request): void
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat mencatat pemakaian bahan.'
            );
        }
    }

    private function toMilliUnits(mixed $value): ?int
    {
        $value = trim((string) $value);

        if (!preg_match('/^(\d{1,11})(?:\.(\d{1,3}))?$/', $value, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 3, '0');

        $result = ($whole * 1000) + $fraction;

        return $result <= self::MAX_STOCK_MILLI ? $result : null;
    }

    private function formatMilliUnits(int $value): string
    {
        return intdiv($value, 1000) . '.' . str_pad(
            (string) ($value % 1000),
            3,
            '0',
            STR_PAD_LEFT
        );
    }
}