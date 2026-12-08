<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockMovement;
use App\Models\StockReceipt;
use App\Models\StockReceiptItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\StockQuantity;
use App\Support\StockCost;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StockReceiptController extends Controller
{
    private const MAX_TOTAL_CENTS = 9999999999999999;

    public function index(Request $request): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        $canViewCosts = $this->canViewCosts($request);

        $receipts = StockReceipt::query()
            ->with(['receivedBy:id,name', 'purchaseOrder:id,po_number'])
            ->withCount('items')
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = mb_strtolower(trim($validated['search']));

                    $query->where(function ($nested) use ($search) {
                        $nested
                            ->whereRaw('LOWER(receipt_number) LIKE ?', ['%' . $search . '%'])
                            ->orWhereRaw('LOWER(supplier_name) LIKE ?', ['%' . $search . '%'])
                            ->orWhereRaw(
                                'LOWER(COALESCE(supplier_invoice_number, \'\')) LIKE ?',
                                ['%' . $search . '%']
                            );
                    });
                }
            )
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $receipts->setCollection(
            $receipts->getCollection()->map(
                fn (StockReceipt $receipt) => $this->receiptPayload($receipt, false, $canViewCosts)
            )
        );

        return response()->json([
            'message' => 'Riwayat penerimaan stok berhasil diambil.',
            'data' => $receipts,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizeInventoryPermission($request, 'inventory.view');

        $canViewCosts = $this->canViewCosts($request);

        $receipt = StockReceipt::query()
            ->with([
                'receivedBy:id,name',
                'purchaseOrder:id,po_number',
                'items.ingredient:id,name,unit',
                'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
            ])
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail penerimaan stok berhasil diambil.',
            'data' => $this->receiptPayload($receipt, true, $canViewCosts),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Reject before request validation can reveal ingredient IDs or state.
        $this->authorizeInventoryPermission($request, 'inventory.stock.manage');

        $isPurchaseOrderReceipt = $request->filled('purchase_order_id');

        // Enforce PO read access before validating foreign IDs to avoid
        // disclosing whether purchase orders or their items exist.
        if ($isPurchaseOrderReceipt) {
            $this->authorizeInventoryPermission($request, 'purchase_order.view');
        }

        if ($isPurchaseOrderReceipt) {
            if ($request->exists('supplier_id') || $request->exists('supplier_name')) {
                throw ValidationException::withMessages([
                    'purchase_order_id' => [
                        'Identitas pemasok penerimaan purchase order diambil langsung dari purchase order.',
                    ],
                ]);
            }

            foreach ((array) $request->input('items', []) as $index => $line) {
                if (is_array($line) && (array_key_exists('ingredient_id', $line) || array_key_exists('unit_cost', $line))) {
                    throw ValidationException::withMessages([
                        'items.' . $index => [
                            'Bahan baku dan harga penerimaan purchase order harus berasal dari item purchase order.',
                        ],
                    ]);
                }
            }
        } else {
            if ($request->exists('supplier_id') && $request->exists('supplier_name')) {
                throw ValidationException::withMessages([
                    'supplier_name' => [
                        'Gunakan supplier_id atau supplier_name manual, bukan keduanya.',
                    ],
                ]);
            }

            foreach ((array) $request->input('items', []) as $index => $line) {
                if (is_array($line) && array_key_exists('purchase_order_item_id', $line)) {
                    throw ValidationException::withMessages([
                        'items.' . $index . '.purchase_order_item_id' => [
                            'Item purchase order hanya boleh digunakan bersama purchase_order_id.',
                        ],
                    ]);
                }
            }
        }

        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'purchase_order_id' => ['nullable', 'integer', 'min:1', 'exists:purchase_orders,id'],
            'supplier_id' => ['nullable', 'required_without_all:purchase_order_id,supplier_name', 'integer', 'min:1', 'exists:suppliers,id'],
            'supplier_name' => [
                'required_without_all:supplier_id,purchase_order_id',
                'nullable',
                'string',
                'max:150',
                function ($attribute, $value, $fail) use ($request) {
                    if (
                        $request->filled('supplier_id')
                        && is_string($value)
                        && trim($value) !== ''
                    ) {
                        $fail('Gunakan supplier_id atau nama pemasok manual, bukan keduanya.');
                        return;
                    }

                    if (
                        !$request->filled('supplier_id')
                        && !$request->filled('purchase_order_id')
                        && (!is_string($value) || mb_strlen(trim($value)) < 2)
                    ) {
                        $fail('Nama pemasok wajib diisi minimal 2 karakter setelah spasi dihapus.');
                    }
                },
            ],
            'supplier_invoice_number' => ['nullable', 'string', 'max:100'],
            'received_at' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.ingredient_id' => [
                'required_without:purchase_order_id',
                'nullable',
                'integer',
                'min:1',
                'distinct',
                'exists:ingredients,id',
            ],
            'items.*.purchase_order_item_id' => [
                'required_with:purchase_order_id',
                'nullable',
                'integer',
                'min:1',
                'distinct',
                'exists:purchase_order_items,id',
            ],
            'items.*.quantity' => [
                'required',
                'string',
                'max:15',
                function ($attribute, $value, $fail) {
                    $quantity = StockQuantity::parse($value);

                    if ($quantity === null || $quantity <= 0) {
                        $fail('Kuantitas harus lebih besar dari nol dan maksimal 3 angka desimal.');
                    }
                },
            ],
            'items.*.unit_cost' => [
                'required_without:purchase_order_id',
                'nullable',
                'string',
                'max:15',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $this->parseMoneyCents($value) === null) {
                        $fail('Harga per satuan harus berupa angka positif atau nol dengan maksimal 2 desimal.');
                    }
                },
            ],
        ]);

        $preparedItems = [];
        $totalCents = 0;

        foreach ($validated['items'] as $index => $line) {
            $quantityMilli = StockQuantity::parse($line['quantity']);
            $unitCostCents = $isPurchaseOrderReceipt
                ? 0
                : $this->parseMoneyCents($line['unit_cost'] ?? null);

            if ($quantityMilli === null || $quantityMilli <= 0 || $unitCostCents === null) {
                throw ValidationException::withMessages([
                    'items.' . $index => ['Detail penerimaan stok tidak valid.'],
                ]);
            }

            $lineTotalCents = $this->calculateLineTotalCents(
                $quantityMilli,
                $unitCostCents
            );

            if (
                $lineTotalCents === null
                || $lineTotalCents > self::MAX_TOTAL_CENTS - $totalCents
            ) {
                throw ValidationException::withMessages([
                    'items.' . $index . '.unit_cost' => [
                        'Nilai total penerimaan melebihi kapasitas penyimpanan.',
                    ],
                ]);
            }

            $totalCents += $lineTotalCents;
            $preparedItems[] = [
                'ingredient_id' => isset($line['ingredient_id']) ? (int) $line['ingredient_id'] : null,
                'purchase_order_item_id' => isset($line['purchase_order_item_id'])
                    ? (int) $line['purchase_order_item_id']
                    : null,
                'quantity_milli' => $quantityMilli,
                'unit_cost_cents' => $unitCostCents,
                'line_total_cents' => $lineTotalCents,
            ];
        }

        $supplierName = isset($validated['supplier_name'])
            ? trim($validated['supplier_name'])
            : null;
        $supplierKey = $supplierName !== null ? mb_strtolower($supplierName) : null;
        $supplierId = isset($validated['supplier_id']) ? (int) $validated['supplier_id'] : null;
        $purchaseOrderId = isset($validated['purchase_order_id'])
            ? (int) $validated['purchase_order_id']
            : null;
        // Invoice identity is case-insensitive; normalize before hashing and
        // persistence so casing cannot bypass the supplier/invoice uniqueness rule.
        $supplierInvoice = isset($validated['supplier_invoice_number'])
            ? mb_strtoupper(trim($validated['supplier_invoice_number']))
            : null;

        if ($supplierInvoice === '') {
            $supplierInvoice = null;
        }

        $actorId = (int) $request->user()->id;
        $receivedAt = Carbon::parse($validated['received_at']);
        $idempotencyKey = $validated['idempotency_key'];

        $fingerprintItems = array_map(
            fn (array $line): array => [
                'ingredient_id' => $line['ingredient_id'],
                'purchase_order_item_id' => $line['purchase_order_item_id'],
                'quantity_milli' => $line['quantity_milli'],
                'unit_cost_cents' => $line['unit_cost_cents'],
            ],
            $preparedItems
        );
        usort(
            $fingerprintItems,
            fn (array $left, array $right): int => ($left['purchase_order_item_id'] ?? $left['ingredient_id'] ?? 0) <=> ($right['purchase_order_item_id'] ?? $right['ingredient_id'] ?? 0)
        );

        $requestHash = hash('sha256', json_encode([
            'supplier_id' => $supplierId,
            'purchase_order_id' => $purchaseOrderId,
            'supplier_key' => $supplierKey,
            'supplier_invoice_number' => $supplierInvoice,
            'received_at' => $receivedAt->toIso8601String(),
            'notes' => isset($validated['notes']) ? trim($validated['notes']) : null,
            'items' => $fingerprintItems,
        ], JSON_THROW_ON_ERROR));

        try {
            $receipt = DB::transaction(function () use (
                $actorId,
                $preparedItems,
                $supplierName,
                $supplierKey,
                $supplierId,
                $purchaseOrderId,
                $supplierInvoice,
                $receivedAt,
                $totalCents,
                $validated,
                $idempotencyKey,
                $requestHash
            ): StockReceipt {
                $actor = User::query()
                    ->with('role')
                    ->lockForUpdate()
                    ->findOrFail($actorId);

                if (!$actor->hasPermission('inventory.stock.manage')) {
                    throw new AuthorizationException(
                        'Kamu tidak memiliki izin untuk menerima stok.'
                    );
                }

                if (
                    $purchaseOrderId !== null
                    && !$actor->hasPermission('purchase_order.view')
                ) {
                    throw new AuthorizationException(
                        'Kamu tidak memiliki izin untuk melihat purchase order yang akan diterima.'
                    );
                }

                $existingReceipt = StockReceipt::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingReceipt) {
                    if (
                        (int) $existingReceipt->received_by !== $actorId
                        || !hash_equals($existingReceipt->request_hash, $requestHash)
                    ) {
                        abort(409, 'Idempotency key sudah digunakan untuk payload penerimaan yang berbeda.');
                    }

                    return $existingReceipt->load([
                        'receivedBy:id,name',
                'purchaseOrder:id,po_number',
                        'items.ingredient:id,name,unit',
                        'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
                    ]);
                }

                $purchaseOrder = null;
                $purchaseOrderItems = collect();

                if ($purchaseOrderId !== null) {
                    $purchaseOrder = PurchaseOrder::query()
                        ->lockForUpdate()
                        ->findOrFail($purchaseOrderId);

                    if (!in_array($purchaseOrder->status, ['APPROVED', 'PARTIALLY_RECEIVED'], true)) {
                        throw ValidationException::withMessages([
                            'purchase_order_id' => [
                                'Purchase order harus berstatus APPROVED atau PARTIALLY_RECEIVED untuk menerima stok.',
                            ],
                        ]);
                    }

                    $purchaseOrderItems = PurchaseOrderItem::query()
                        ->where('purchase_order_id', $purchaseOrder->id)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    $canonicalItems = [];
                    $canonicalTotalCents = 0;

                    foreach ($preparedItems as $index => $line) {
                        $purchaseOrderItemId = $line['purchase_order_item_id'];

                        if (
                            $purchaseOrderItemId === null
                            || !$purchaseOrderItems->has($purchaseOrderItemId)
                        ) {
                            throw ValidationException::withMessages([
                                'items.' . $index . '.purchase_order_item_id' => [
                                    'Item tidak termasuk dalam purchase order yang dipilih.',
                                ],
                            ]);
                        }

                        $purchaseOrderItem = $purchaseOrderItems->get($purchaseOrderItemId);
                        $orderedQuantity = StockQuantity::parse((string) $purchaseOrderItem->ordered_quantity);
                        $alreadyReceived = StockQuantity::parse((string) $purchaseOrderItem->received_quantity);
                        $remainingQuantity = $orderedQuantity !== null && $alreadyReceived !== null
                            ? $orderedQuantity - $alreadyReceived
                            : -1;

                        if ($remainingQuantity <= 0 || $line['quantity_milli'] > $remainingQuantity) {
                            throw ValidationException::withMessages([
                                'items.' . $index . '.quantity' => [
                                    'Kuantitas penerimaan melebihi sisa kuantitas pada purchase order.',
                                ],
                            ]);
                        }

                        $unitCostCents = $this->parseMoneyCents((string) $purchaseOrderItem->unit_cost);
                        if ($unitCostCents === null) {
                            throw ValidationException::withMessages([
                                'items.' . $index => ['Harga pada purchase order tidak valid.'],
                            ]);
                        }

                        $lineTotalCents = $this->calculateLineTotalCents(
                            $line['quantity_milli'],
                            $unitCostCents
                        );

                        if (
                            $lineTotalCents === null
                            || $lineTotalCents > self::MAX_TOTAL_CENTS - $canonicalTotalCents
                        ) {
                            throw ValidationException::withMessages([
                                'items.' . $index => ['Total penerimaan melebihi kapasitas penyimpanan.'],
                            ]);
                        }

                        $canonicalTotalCents += $lineTotalCents;
                        $canonicalItems[] = [
                            'ingredient_id' => (int) $purchaseOrderItem->ingredient_id,
                            'purchase_order_item_id' => (int) $purchaseOrderItem->id,
                            'quantity_milli' => $line['quantity_milli'],
                            'unit_cost_cents' => $unitCostCents,
                            'line_total_cents' => $lineTotalCents,
                        ];
                    }

                    $preparedItems = $canonicalItems;
                    $totalCents = $canonicalTotalCents;
                    $supplierId = (int) $purchaseOrder->supplier_id;
                    $supplier = Supplier::query()
                        ->lockForUpdate()
                        ->findOrFail($supplierId);
                    $supplierName = $supplier->name;
                    $supplierKey = mb_strtolower(trim($supplierName));
                } else {
                    $supplier = null;
                    if ($supplierId !== null) {
                        $supplier = Supplier::query()
                            ->lockForUpdate()
                            ->findOrFail($supplierId);

                        if (!$supplier->is_active) {
                            throw ValidationException::withMessages([
                                'supplier_id' => ['Pemasok nonaktif tidak dapat digunakan untuk penerimaan stok baru.'],
                            ]);
                        }

                        $supplierName = $supplier->name;
                        $supplierKey = mb_strtolower(trim($supplierName));
                    }
                }

                $duplicateInvoice = false;
                if ($supplierInvoice !== null) {
                    $duplicateInvoice = StockReceipt::query()
                        ->whereRaw('LOWER(supplier_invoice_number) = ?', [mb_strtolower($supplierInvoice)])
                        ->where(function ($query) use ($supplierId, $supplierKey) {
                            if ($supplierId !== null) {
                                $query->where('supplier_id', $supplierId);
                            } else {
                                $query->whereNull('supplier_id')
                                    ->where('supplier_key', $supplierKey);
                            }
                        })
                        ->exists();
                }

                if ($duplicateInvoice) {
                    throw ValidationException::withMessages([
                        'supplier_invoice_number' => [
                            'Nomor faktur pemasok ini sudah pernah dicatat.',
                        ],
                    ]);
                }

                $ingredientIds = collect($preparedItems)
                    ->pluck('ingredient_id')
                    ->unique()
                    ->sort()
                    ->values()
                    ->all();

                $ingredients = Ingredient::query()
                    ->whereIn('id', $ingredientIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                if ($ingredients->count() !== count($ingredientIds)) {
                    throw ValidationException::withMessages([
                        'items' => ['Satu atau lebih bahan baku tidak ditemukan.'],
                    ]);
                }

                foreach ($ingredients as $ingredient) {
                    if (!$ingredient->is_active) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'Bahan baku nonaktif tidak dapat menerima stok.',
                            ],
                        ]);
                    }
                }

                // A PO quantity is denominated in its immutable unit snapshot.
                // Reject receiving if the live ingredient unit changed after approval.
                foreach ($preparedItems as $index => $line) {
                    $purchaseOrderItemId = $line['purchase_order_item_id'] ?? null;
                    if ($purchaseOrderItemId === null) {
                        continue;
                    }

                    $purchaseOrderItem = $purchaseOrderItems->get($purchaseOrderItemId);
                    $ingredient = $ingredients->get($line['ingredient_id']);

                    if (
                        !$purchaseOrderItem
                        || !$ingredient
                        || $purchaseOrderItem->unit_snapshot !== $ingredient->unit
                    ) {
                        throw ValidationException::withMessages([
                            'items.' . $index . '.purchase_order_item_id' => [
                                'Satuan bahan baku telah berubah sejak purchase order dibuat. Periksa satuan dan buat purchase order baru sebelum menerima stok.',
                            ],
                        ]);
                    }
                }

                $receipt = StockReceipt::create([
                    'receipt_number' => 'SR-' . Str::upper((string) Str::ulid()),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'supplier_id' => $supplierId,
                    'purchase_order_id' => $purchaseOrder?->id,
                    'supplier_name' => $supplierName,
                    'supplier_key' => $supplierKey,
                    'supplier_invoice_number' => $supplierInvoice,
                    'received_by' => $actor->id,
                    'received_at' => $receivedAt,
                    'total_amount' => $this->formatMoneyCents($totalCents),
                    'notes' => isset($validated['notes'])
                        ? trim($validated['notes'])
                        : null,
                ]);

                $auditItems = [];

                foreach ($preparedItems as $line) {
                    /** @var Ingredient $ingredient */
                    $ingredient = $ingredients->get($line['ingredient_id']);
                    $stockBefore = StockQuantity::parse((string) $ingredient->current_stock);
                    $quantity = $line['quantity_milli'];

                    if (
                        $stockBefore === null
                        || $quantity > StockQuantity::MAX_MILLI - $stockBefore
                    ) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'Penerimaan stok melebihi kapasitas saldo bahan baku '
                                . $ingredient->name . '.',
                            ],
                        ]);
                    }

                    $stockAfter = $stockBefore + $quantity;

                    $existingCostRaw = $ingredient->getRawOriginal('average_unit_cost');
                    $existingCostCents = StockCost::parseMoneyCents($existingCostRaw);

                    if ($existingCostRaw !== null && $existingCostCents === null) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'Cost basis bahan baku tidak valid. Rekonsiliasi data sebelum menerima stok.',
                            ],
                        ]);
                    }

                    try {
                        $averageUnitCostCents = StockCost::weightedAverageCostCents(
                            $stockBefore,
                            $existingCostCents,
                            $quantity,
                            $line['unit_cost_cents']
                        );
                    } catch (\OverflowException) {
                        throw ValidationException::withMessages([
                            'items' => [
                                'Nilai persediaan bahan baku melebihi kapasitas valuasi. Periksa saldo dan harga satuan sebelum menerima stok.',
                            ],
                        ]);
                    }

                    $quantityFormatted = StockQuantity::format($quantity);
                    $beforeFormatted = StockQuantity::format($stockBefore);
                    $afterFormatted = StockQuantity::format($stockAfter);
                    $unitCostFormatted = $this->formatMoneyCents($line['unit_cost_cents']);
                    $lineTotalFormatted = $this->formatMoneyCents($line['line_total_cents']);
                    $purchaseOrderItem = isset($line['purchase_order_item_id'])
                        ? $purchaseOrderItems->get($line['purchase_order_item_id'])
                        : null;
                    $ingredientNameSnapshot = $purchaseOrderItem?->ingredient_name_snapshot
                        ?? $ingredient->name;
                    $unitSnapshot = $purchaseOrderItem?->unit_snapshot
                        ?? $ingredient->unit;

                    $movement = StockMovement::create([
                        'ingredient_id' => $ingredient->id,
                        'user_id' => $actor->id,
                        'type' => 'IN',
                        'quantity' => $quantityFormatted,
                        'stock_before' => $beforeFormatted,
                        'stock_after' => $afterFormatted,
                        'reason' => 'Penerimaan stok ' . $receipt->receipt_number
                            . ' dari ' . $supplierName,
                        'movement_at' => $receivedAt,
                    ]);

                    $ingredient->update([
                        'current_stock' => $afterFormatted,
                        'average_unit_cost' => StockCost::formatMoneyCents(
                            $averageUnitCostCents
                        ),
                    ]);

                    StockReceiptItem::create([
                        'stock_receipt_id' => $receipt->id,
                        'ingredient_id' => $ingredient->id,
                        'stock_movement_id' => $movement->id,
                        'purchase_order_item_id' => $line['purchase_order_item_id'] ?? null,
                        'ingredient_name_snapshot' => $ingredientNameSnapshot,
                        'unit_snapshot' => $unitSnapshot,
                        'quantity' => $quantityFormatted,
                        'unit_cost' => $unitCostFormatted,
                        'line_total' => $lineTotalFormatted,
                    ]);

                    if ($purchaseOrder !== null) {
                        $receivedQuantity = StockQuantity::parse(
                            (string) $purchaseOrderItem->received_quantity
                        );

                        if ($receivedQuantity === null) {
                            throw ValidationException::withMessages([
                                'items' => ['Saldo penerimaan purchase order tidak valid.'],
                            ]);
                        }

                        $purchaseOrderItem->update([
                            'received_quantity' => StockQuantity::format(
                                $receivedQuantity + $quantity
                            ),
                        ]);
                    }

                    $auditItems[] = [
                        'ingredient_id' => $ingredient->id,
                        'ingredient_name' => $ingredientNameSnapshot,
                        'unit' => $unitSnapshot,
                        'quantity' => $quantityFormatted,
                        'unit_cost' => $unitCostFormatted,
                        'line_total' => $lineTotalFormatted,
                        'stock_before' => $beforeFormatted,
                        'stock_after' => $afterFormatted,
                        'stock_movement_id' => $movement->id,
                    ];
                }

                if ($purchaseOrder !== null) {
                    $allItemsReceived = $purchaseOrderItems->every(
                        function (PurchaseOrderItem $purchaseOrderItem): bool {
                            $ordered = StockQuantity::parse(
                                (string) $purchaseOrderItem->ordered_quantity
                            );
                            $received = StockQuantity::parse(
                                (string) $purchaseOrderItem->received_quantity
                            );

                            return $ordered !== null
                                && $received !== null
                                && $received >= $ordered;
                        }
                    );

                    $purchaseOrder->update([
                        'status' => $allItemsReceived ? 'RECEIVED' : 'PARTIALLY_RECEIVED',
                    ]);

                    AuditLog::create([
                        'user_id' => $actor->id,
                        'action' => 'RECEIVE_PURCHASE_ORDER_STOCK',
                        'entity_type' => 'PURCHASE_ORDER',
                        'entity_id' => $purchaseOrder->id,
                        'metadata' => [
                            'po_number' => $purchaseOrder->po_number,
                            'stock_receipt_id' => $receipt->id,
                            'status' => $allItemsReceived ? 'RECEIVED' : 'PARTIALLY_RECEIVED',
                        ],
                        'created_at' => now(),
                    ]);
                }

                AuditLog::create([
                    'user_id' => $actor->id,
                    'action' => 'RECEIVE_STOCK',
                    'entity_type' => 'STOCK_RECEIPT',
                    'entity_id' => $receipt->id,
                    'metadata' => [
                        'receipt_number' => $receipt->receipt_number,
                        'supplier_id' => $supplierId,
                        'purchase_order_id' => $purchaseOrder?->id,
                        'purchase_order_number' => $purchaseOrder?->po_number,
                        'supplier_name' => $supplierName,
                        'supplier_invoice_number' => $supplierInvoice,
                                    'items' => $auditItems,
                    ],
                    'created_at' => now(),
                ]);

                return $receipt->load([
                    'receivedBy:id,name',
                'purchaseOrder:id,po_number',
                    'items.ingredient:id,name,unit',
                    'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
                ]);
            }, 3);
        } catch (QueryException $exception) {
            // The idempotency fallback reads an existing receipt after the
            // failed transaction. Re-check permissions before that read.
            $this->authorizeInventoryPermission($request, 'inventory.stock.manage');

            if ($purchaseOrderId !== null) {
                $this->authorizeInventoryPermission($request, 'purchase_order.view');
            }

            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if (in_array($sqlState, ['23000', '23505'], true)) {
                $existingReceipt = StockReceipt::query()
                    ->with([
                        'receivedBy:id,name',
                'purchaseOrder:id,po_number',
                        'items.ingredient:id,name,unit',
                        'items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at',
                    ])
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingReceipt) {
                    if (
                        (int) $existingReceipt->received_by !== $actorId
                        || !hash_equals($existingReceipt->request_hash, $requestHash)
                    ) {
                        abort(409, 'Idempotency key sudah digunakan untuk payload penerimaan yang berbeda.');
                    }

                    $receipt = $existingReceipt;
                } else {
                    throw ValidationException::withMessages([
                        'supplier_invoice_number' => [
                            'Penerimaan dengan faktur pemasok yang sama sudah tercatat.',
                        ],
                    ]);
                }
            } else {
                throw $exception;
            }
        }

        return response()->json([
            'message' => 'Penerimaan stok berhasil dicatat dan saldo bahan baku diperbarui.',
            'data' => $this->receiptPayload(
                $receipt,
                true,
                $this->canViewCosts($request)
            ),
        ], 201);
    }

    /** Resolve sensitive cost visibility from the persisted actor role. */
    private function canViewCosts(Request $request): bool
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        return $actor->role?->slug === 'owner'
            || $actor->hasPermission('inventory.stock.manage');
    }

    private function authorizeInventoryPermission(
        Request $request,
        string $permission
    ): void {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use ($actorId, $permission): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->hasPermission($permission);
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses penerimaan stok.'
            );
        }
    }

    private function parseMoneyCents(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }

        $value = trim((string) $value);

        if (!preg_match('/\A(\d{1,12})(?:\.(\d{1,2}))?\z/', $value, $matches)) {
            return null;
        }

        $whole = (int) $matches[1];
        $fraction = (int) str_pad($matches[2] ?? '', 2, '0');

        return ($whole * 100) + $fraction;
    }

    private function calculateLineTotalCents(
        int $quantityMilli,
        int $unitCostCents
    ): ?int {
        if (
            $unitCostCents > 0
            && $quantityMilli > intdiv(PHP_INT_MAX - 500, $unitCostCents)
        ) {
            return null;
        }

        $product = $quantityMilli * $unitCostCents;
        $lineTotal = intdiv($product + 500, 1000);

        return $lineTotal <= self::MAX_TOTAL_CENTS ? $lineTotal : null;
    }

    private function formatMoneyCents(int $cents): string
    {
        return intdiv($cents, 100) . '.'
            . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function receiptPayload(
        StockReceipt $receipt,
        bool $includeItems = false,
        bool $includeCosts = false
    ): array {
        $payload = [
            'id' => $receipt->id,
            'receipt_number' => $receipt->receipt_number,
            'supplier_id' => $receipt->supplier_id,
            'purchase_order_id' => $receipt->purchase_order_id,
            'purchase_order_number' => $receipt->relationLoaded('purchaseOrder') && $receipt->purchaseOrder
                ? $receipt->purchaseOrder->po_number
                : null,
            'supplier_name' => $receipt->supplier_name,
            'supplier_invoice_number' => $receipt->supplier_invoice_number,
            'received_at' => $receipt->received_at?->toIso8601String(),
            'notes' => $receipt->notes,
            'received_by' => $receipt->relationLoaded('receivedBy') && $receipt->receivedBy
                ? [
                    'id' => $receipt->receivedBy->id,
                    'name' => $receipt->receivedBy->name,
                ]
                : null,
            'items_count' => $receipt->relationLoaded('items')
                ? $receipt->items->count()
                : ($receipt->items_count ?? 0),
        ];

        if ($includeCosts) {
            $payload['total_amount'] = $receipt->total_amount;
        }

        if ($includeItems && $receipt->relationLoaded('items')) {
            $payload['items'] = $receipt->items->map(
                function (StockReceiptItem $item) use ($includeCosts): array {
                    $itemPayload = [
                        'id' => $item->id,
                        'ingredient_id' => $item->ingredient_id,
                        'purchase_order_item_id' => $item->purchase_order_item_id,
                        'ingredient_name' => $item->ingredient_name_snapshot,
                        'unit' => $item->unit_snapshot,
                        'quantity' => $item->quantity,
                        'stock_movement' => $item->relationLoaded('stockMovement')
                            && $item->stockMovement
                                ? [
                                    'id' => $item->stockMovement->id,
                                    'type' => $item->stockMovement->type,
                                    'quantity' => $item->stockMovement->quantity,
                                    'stock_before' => $item->stockMovement->stock_before,
                                    'stock_after' => $item->stockMovement->stock_after,
                                    'movement_at' => $item->stockMovement->movement_at,
                                ]
                                : null,
                    ];

                    if ($includeCosts) {
                        $itemPayload['unit_cost'] = $item->unit_cost;
                        $itemPayload['line_total'] = $item->line_total;
                    }

                    return $itemPayload;
                }
            )->values()->all();
        }

        return $payload;
    }
}
