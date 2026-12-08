<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\StockQuantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseOrderController extends Controller
{
    private const MAX_TOTAL_CENTS = 9999999999999999;

    public function lookups(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'purchase_order.view');

        return response()->json([
            'message' => 'Referensi purchase order berhasil diambil.',
            'data' => [
                'suppliers' => Supplier::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->limit(250)
                    ->get(['id', 'name'])
                    ->map(fn (Supplier $supplier): array => [
                        'id' => $supplier->id,
                        'name' => $supplier->name,
                    ])
                    ->values(),
                'ingredients' => Ingredient::query()
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->limit(500)
                    ->get(['id', 'name', 'unit'])
                    ->map(fn (Ingredient $ingredient): array => [
                        'id' => $ingredient->id,
                        'name' => $ingredient->name,
                        'unit' => $ingredient->unit,
                    ])
                    ->values(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'purchase_order.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'in:DRAFT,APPROVED,PARTIALLY_RECEIVED,RECEIVED,CANCELLED,all'],
            'supplier_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $canViewCosts = $this->canViewCosts($request->user());

        $orders = PurchaseOrder::query()
            ->with('supplier:id,name')
            ->withCount(['items', 'stockReceipts'])
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = mb_strtolower(trim($validated['search']));
                    $query->where(function ($nested) use ($search) {
                        $nested
                            ->whereRaw('LOWER(po_number) LIKE ?', ['%' . $search . '%'])
                            ->orWhereHas('supplier', fn ($supplierQuery) =>
                                $supplierQuery->whereRaw('LOWER(name) LIKE ?', ['%' . $search . '%'])
                            );
                    });
                }
            )
            ->when(
                isset($validated['status']) && $validated['status'] !== 'all',
                fn ($query) => $query->where('status', $validated['status'])
            )
            ->when(
                isset($validated['supplier_id']),
                fn ($query) => $query->where('supplier_id', $validated['supplier_id'])
            )
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $orders->setCollection(
            $orders->getCollection()->map(
                fn (PurchaseOrder $order) => $this->orderPayload($order, false, $canViewCosts)
            )
        );

        return response()->json([
            'message' => 'Daftar purchase order berhasil diambil.',
            'data' => $orders,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizeAccess($request, 'purchase_order.view');
        $canViewCosts = $this->canViewCosts($request->user());

        $order = PurchaseOrder::query()
            ->with([
                'supplier:id,name,contact_person,phone_e164,email',
                'creator:id,name',
                'approver:id,name',
                'canceller:id,name',
                'items.ingredient:id,name,unit',
            ])
            ->withCount('stockReceipts')
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail purchase order berhasil diambil.',
            'data' => $this->orderPayload($order, true, $canViewCosts),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAccess($request, 'purchase_order.manage');

        $validated = $this->validateOrderInput($request);
        $prepared = $this->prepareItems($validated['items']);
        $subtotalCents = array_sum(array_column($prepared, 'line_total_cents'));

        if ($subtotalCents > self::MAX_TOTAL_CENTS) {
            throw ValidationException::withMessages([
                'items' => ['Total purchase order melebihi kapasitas penyimpanan.'],
            ]);
        }

        $supplierId = (int) $validated['supplier_id'];
        $orderedAt = $validated['ordered_at'];
        $expectedAt = $validated['expected_at'] ?? null;
        $notes = isset($validated['notes']) ? trim($validated['notes']) : null;
        $actorId = (int) $request->user()->id;
        $idempotencyKey = $validated['idempotency_key'];

        $requestHash = $this->requestHash(
            $supplierId,
            $orderedAt,
            $expectedAt,
            $notes,
            $prepared
        );

        try {
            $order = DB::transaction(function () use (
                $actorId,
                $supplierId,
                $orderedAt,
                $expectedAt,
                $notes,
                $prepared,
                $subtotalCents,
                $idempotencyKey,
                $requestHash
            ): PurchaseOrder {
                $actor = $this->lockActor($actorId, 'purchase_order.manage');

                $existing = PurchaseOrder::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (
                        (int) $existing->created_by !== $actorId
                        || !hash_equals($existing->request_hash, $requestHash)
                    ) {
                        abort(409, 'Idempotency key sudah digunakan untuk purchase order yang berbeda.');
                    }

                    return $existing->load(['supplier:id,name', 'items.ingredient:id,name,unit']);
                }

                $supplier = Supplier::query()
                    ->lockForUpdate()
                    ->findOrFail($supplierId);

                if (!$supplier->is_active) {
                    throw ValidationException::withMessages([
                        'supplier_id' => ['Pemasok nonaktif tidak dapat digunakan untuk purchase order baru.'],
                    ]);
                }

                $ingredientIds = collect($prepared)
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
                            'items' => ['Bahan baku nonaktif tidak dapat dimasukkan ke purchase order.'],
                        ]);
                    }
                }

                $order = PurchaseOrder::create([
                    'po_number' => 'PO-' . Str::upper((string) Str::ulid()),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'supplier_id' => $supplier->id,
                    'status' => 'DRAFT',
                    'ordered_at' => $orderedAt,
                    'expected_at' => $expectedAt,
                    'subtotal' => $this->formatMoneyCents($subtotalCents),
                    'notes' => $notes,
                    'created_by' => $actor->id,
                ]);

                foreach ($prepared as $line) {
                    $ingredient = $ingredients->get($line['ingredient_id']);

                    PurchaseOrderItem::create([
                        'purchase_order_id' => $order->id,
                        'ingredient_id' => $ingredient->id,
                        'ingredient_name_snapshot' => $ingredient->name,
                        'unit_snapshot' => $ingredient->unit,
                        'ordered_quantity' => StockQuantity::format($line['quantity_milli']),
                        'received_quantity' => '0.000',
                        'unit_cost' => $this->formatMoneyCents($line['unit_cost_cents']),
                        'line_total' => $this->formatMoneyCents($line['line_total_cents']),
                    ]);
                }

                $this->writeAudit(
                    $actor->id,
                    'CREATE_PURCHASE_ORDER',
                    $order,
                    [
                        'supplier_id' => $supplier->id,
                        'item_count' => count($prepared),
                                    'status' => 'DRAFT',
                    ]
                );

                return $order->load(['supplier:id,name', 'items.ingredient:id,name,unit', 'creator:id,name']);
            }, 3);
        } catch (QueryException $exception) {
            // A uniqueness race can leave the transaction before the idempotency
            // replay lookup. Re-check persisted permission before reading the
            // existing order, since the actor may have been demoted meanwhile.
            $this->authorizeAccess($request, 'purchase_order.manage');

            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());

            if (!in_array($sqlState, ['23000', '23505'], true)) {
                throw $exception;
            }

            $existing = PurchaseOrder::query()
                ->with(['supplier:id,name', 'items.ingredient:id,name,unit'])
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (
                !$existing
                || (int) $existing->created_by !== $actorId
                || !hash_equals($existing->request_hash, $requestHash)
            ) {
                throw ValidationException::withMessages([
                    'idempotency_key' => ['Purchase order dengan kunci tersebut sudah tercatat.'],
                ]);
            }

            $order = $existing;
        }

        return response()->json([
            'message' => 'Purchase order berhasil dibuat sebagai draft.',
            'data' => $this->orderPayload($order, true, $this->canViewCosts($request->user())),
        ], 201);
    }

    public function updateDraft(Request $request, int $id): JsonResponse
    {
        $this->authorizeAccess($request, 'purchase_order.manage');

        $validated = $this->validateOrderInput($request, true);
        $prepared = $this->prepareItems($validated['items']);
        $subtotalCents = array_sum(array_column($prepared, 'line_total_cents'));

        if ($subtotalCents > self::MAX_TOTAL_CENTS) {
            throw ValidationException::withMessages([
                'items' => ['Total purchase order melebihi kapasitas penyimpanan.'],
            ]);
        }

        $actorId = (int) $request->user()->id;

        $order = DB::transaction(function () use (
            $actorId,
            $id,
            $validated,
            $prepared,
            $subtotalCents
        ): PurchaseOrder {
            $actor = $this->lockActor($actorId, 'purchase_order.manage');
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($id);

            if ($order->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya purchase order berstatus DRAFT yang dapat diubah.'],
                ]);
            }

            $supplier = Supplier::query()
                ->lockForUpdate()
                ->findOrFail((int) $validated['supplier_id']);

            if (!$supplier->is_active) {
                throw ValidationException::withMessages([
                    'supplier_id' => ['Pemasok nonaktif tidak dapat digunakan.'],
                ]);
            }

            $ingredientIds = collect($prepared)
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
                        'items' => ['Bahan baku nonaktif tidak dapat dimasukkan ke purchase order.'],
                    ]);
                }
            }

            $order->update([
                'supplier_id' => $supplier->id,
                'ordered_at' => $validated['ordered_at'],
                'expected_at' => $validated['expected_at'] ?? null,
                'subtotal' => $this->formatMoneyCents($subtotalCents),
                'notes' => isset($validated['notes']) ? trim($validated['notes']) : null,
            ]);

            $order->items()->delete();

            foreach ($prepared as $line) {
                $ingredient = $ingredients->get($line['ingredient_id']);

                PurchaseOrderItem::create([
                    'purchase_order_id' => $order->id,
                    'ingredient_id' => $ingredient->id,
                    'ingredient_name_snapshot' => $ingredient->name,
                    'unit_snapshot' => $ingredient->unit,
                    'ordered_quantity' => StockQuantity::format($line['quantity_milli']),
                    'received_quantity' => '0.000',
                    'unit_cost' => $this->formatMoneyCents($line['unit_cost_cents']),
                    'line_total' => $this->formatMoneyCents($line['line_total_cents']),
                ]);
            }

            $this->writeAudit(
                $actor->id,
                'UPDATE_PURCHASE_ORDER',
                $order,
                [
                    'supplier_id' => $supplier->id,
                    'item_count' => count($prepared),
                        ]
            );

            return $order->fresh()->load(['supplier:id,name', 'items.ingredient:id,name,unit', 'creator:id,name']);
        }, 3);

        return response()->json([
            'message' => 'Draft purchase order berhasil diperbarui.',
            'data' => $this->orderPayload($order, true, $this->canViewCosts($request->user())),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $order = DB::transaction(function () use ($actorId, $id): PurchaseOrder {
            $actor = $this->lockActor($actorId, 'purchase_order.approve');
            $order = PurchaseOrder::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($order->status !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'status' => ['Hanya purchase order DRAFT yang dapat disetujui.'],
                ]);
            }

            $supplier = Supplier::query()
                ->lockForUpdate()
                ->findOrFail($order->supplier_id);

            if (!$supplier->is_active) {
                throw ValidationException::withMessages([
                    'supplier_id' => ['Pemasok harus aktif saat purchase order disetujui.'],
                ]);
            }

            $orderItems = $order->items()
                ->orderBy('ingredient_id')
                ->get();

            if ($orderItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Purchase order harus memiliki minimal satu item.'],
                ]);
            }

            $ingredientIds = $orderItems->pluck('ingredient_id')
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
                    'items' => ['Satu atau lebih bahan baku purchase order tidak lagi tersedia.'],
                ]);
            }

            foreach ($orderItems as $item) {
                $ingredient = $ingredients->get($item->ingredient_id);

                if (
                    !$ingredient
                    || !$ingredient->is_active
                    || $ingredient->unit !== $item->unit_snapshot
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'Semua bahan baku harus aktif dan satuannya harus sesuai dengan snapshot purchase order sebelum disetujui.',
                        ],
                    ]);
                }
            }

            $order->update([
                'status' => 'APPROVED',
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->writeAudit(
                $actor->id,
                'APPROVE_PURCHASE_ORDER',
                $order,
                ['status' => 'APPROVED']
            );

            return $order->fresh()->load(['supplier:id,name', 'items.ingredient:id,name,unit', 'approver:id,name']);
        }, 3);

        return response()->json([
            'message' => 'Purchase order berhasil disetujui.',
            'data' => $this->orderPayload($order, true, $this->canViewCosts($request->user())),
        ]);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $order = DB::transaction(function () use ($actorId, $id): PurchaseOrder {
            $actor = $this->lockActor($actorId, 'purchase_order.manage');
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($id);

            if (!in_array($order->status, ['DRAFT', 'APPROVED', 'PARTIALLY_RECEIVED'], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Purchase order ini tidak dapat dibatalkan pada status saat ini.'],
                ]);
            }

            $previousStatus = $order->status;

            $order->update([
                'status' => 'CANCELLED',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
            ]);

            $this->writeAudit(
                $actor->id,
                'CANCEL_PURCHASE_ORDER',
                $order,
                [
                    'previous_status' => $previousStatus,
                    'status' => 'CANCELLED',
                ]
            );

            return $order->fresh()->load(['supplier:id,name', 'items.ingredient:id,name,unit', 'canceller:id,name']);
        }, 3);

        return response()->json([
            'message' => 'Purchase order berhasil dibatalkan. Riwayat penerimaan yang sudah terjadi tetap dipertahankan.',
            'data' => $this->orderPayload($order, true, $this->canViewCosts($request->user())),
        ]);
    }

    private function validateOrderInput(Request $request, bool $isUpdate = false): array
    {
        return $request->validate([
            'idempotency_key' => $isUpdate ? ['prohibited'] : ['required', 'uuid'],
            'supplier_id' => ['required', 'integer', 'min:1', 'exists:suppliers,id'],
            'ordered_at' => ['required', 'date'],
            'expected_at' => ['nullable', 'date', 'after_or_equal:ordered_at'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.ingredient_id' => ['required', 'integer', 'min:1', 'distinct', 'exists:ingredients,id'],
            'items.*.quantity' => [
                'required',
                'string',
                'max:15',
                function ($attribute, $value, $fail) {
                    $quantity = StockQuantity::parse($value);
                    if ($quantity === null || $quantity <= 0) {
                        $fail('Kuantitas pemesanan harus lebih besar dari nol dan maksimal 3 angka desimal.');
                    }
                },
            ],
            'items.*.unit_cost' => [
                'required',
                'string',
                'max:15',
                function ($attribute, $value, $fail) {
                    if ($this->parseMoneyCents($value) === null) {
                        $fail('Harga satuan harus berupa angka positif atau nol dengan maksimal 2 desimal.');
                    }
                },
            ],
        ]);
    }

    private function prepareItems(array $items): array
    {
        $prepared = [];
        $total = 0;

        foreach ($items as $index => $item) {
            $quantityMilli = StockQuantity::parse($item['quantity']);
            $unitCostCents = $this->parseMoneyCents($item['unit_cost']);

            if ($quantityMilli === null || $quantityMilli <= 0 || $unitCostCents === null) {
                throw ValidationException::withMessages([
                    'items.' . $index => ['Item purchase order tidak valid.'],
                ]);
            }

            if (
                $unitCostCents > 0
                && $quantityMilli > intdiv(PHP_INT_MAX - 500, $unitCostCents)
            ) {
                throw ValidationException::withMessages([
                    'items.' . $index . '.unit_cost' => ['Nilai item melebihi kapasitas perhitungan.'],
                ]);
            }

            $lineTotal = intdiv(($quantityMilli * $unitCostCents) + 500, 1000);
            if ($lineTotal > self::MAX_TOTAL_CENTS - $total) {
                throw ValidationException::withMessages([
                    'items.' . $index . '.unit_cost' => ['Total purchase order melebihi kapasitas penyimpanan.'],
                ]);
            }

            $total += $lineTotal;
            $prepared[] = [
                'ingredient_id' => (int) $item['ingredient_id'],
                'quantity_milli' => $quantityMilli,
                'unit_cost_cents' => $unitCostCents,
                'line_total_cents' => $lineTotal,
            ];
        }

        return $prepared;
    }

    private function requestHash(
        int $supplierId,
        string $orderedAt,
        ?string $expectedAt,
        ?string $notes,
        array $prepared
    ): string {
        $fingerprint = array_map(
            fn (array $line): array => [
                'ingredient_id' => $line['ingredient_id'],
                'quantity_milli' => $line['quantity_milli'],
                'unit_cost_cents' => $line['unit_cost_cents'],
            ],
            $prepared
        );
        usort(
            $fingerprint,
            fn (array $left, array $right): int => $left['ingredient_id'] <=> $right['ingredient_id']
        );

        return hash('sha256', json_encode([
            'supplier_id' => $supplierId,
            'ordered_at' => $orderedAt,
            'expected_at' => $expectedAt,
            'notes' => $notes,
            'items' => $fingerprint,
        ], JSON_THROW_ON_ERROR));
    }

    private function authorizeAccess(Request $request, string $permission): void
    {
        $actorId = (int) $request->user()->id;

        DB::transaction(function () use ($actorId, $permission): void {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission($permission)) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengakses purchase order.'
                );
            }
        });
    }

    private function lockActor(int $actorId, string $permission): User
    {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($actorId);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk melakukan tindakan purchase order ini.'
            );
        }

        return $actor;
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

        return ((int) $matches[1] * 100)
            + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function formatMoneyCents(int $cents): string
    {
        return intdiv($cents, 100) . '.'
            . str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    private function canViewCosts(User $user): bool
    {
        // Re-read persisted role state to avoid cost disclosure via stale relations.
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $user->id);

        return $actor->role?->slug === 'owner'
            || $actor->hasPermission('purchase_order.manage')
            || $actor->hasPermission('purchase_order.approve');
    }

    private function orderPayload(
        PurchaseOrder $order,
        bool $includeItems = false,
        bool $includeCosts = false
    ): array
    {
        $payload = [
            'id' => $order->id,
            'po_number' => $order->po_number,
            'supplier' => $order->relationLoaded('supplier') && $order->supplier
                ? ['id' => $order->supplier->id, 'name' => $order->supplier->name]
                : null,
            'supplier_id' => $order->supplier_id,
            'status' => $order->status,
            'ordered_at' => $order->ordered_at?->toDateString(),
            'expected_at' => $order->expected_at?->toDateString(),
            'notes' => $order->notes,
            'items_count' => $order->relationLoaded('items')
                ? $order->items->count()
                : ($order->items_count ?? 0),
            'stock_receipts_count' => (int) ($order->stock_receipts_count ?? 0),
            'created_at' => $order->created_at?->toIso8601String(),
            'approved_at' => $order->approved_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
        ];

        if ($includeCosts) {
            $payload['subtotal'] = $order->subtotal;
        }

        if ($includeItems && $order->relationLoaded('items')) {
            $payload['items'] = $order->items->map(
                function (PurchaseOrderItem $item) use ($includeCosts): array {
                    $orderedMilli = StockQuantity::parse((string) $item->ordered_quantity);
                    $receivedMilli = StockQuantity::parse((string) $item->received_quantity);

                    if ($orderedMilli === null || $receivedMilli === null) {
                        throw new \LogicException('Purchase order quantity snapshot is invalid.');
                    }

                    $itemPayload = [
                        'id' => $item->id,
                        'ingredient_id' => $item->ingredient_id,
                        'ingredient_name' => $item->ingredient_name_snapshot,
                        'unit' => $item->unit_snapshot,
                        'ordered_quantity' => $item->ordered_quantity,
                        'received_quantity' => $item->received_quantity,
                        'remaining_quantity' => StockQuantity::format(
                            max(0, $orderedMilli - $receivedMilli)
                        ),
                    ];

                    if ($includeCosts) {
                        $itemPayload['unit_cost'] = $item->unit_cost;
                        $itemPayload['line_total'] = $item->line_total;
                    }

                    return $itemPayload;
                }
            )->values()->all();

            $payload['created_by'] = $order->relationLoaded('creator') && $order->creator
                ? ['id' => $order->creator->id, 'name' => $order->creator->name]
                : null;
            $payload['approved_by'] = $order->relationLoaded('approver') && $order->approver
                ? ['id' => $order->approver->id, 'name' => $order->approver->name]
                : null;
            $payload['cancelled_by'] = $order->relationLoaded('canceller') && $order->canceller
                ? ['id' => $order->canceller->id, 'name' => $order->canceller->name]
                : null;
        }

        return $payload;
    }

    private function writeAudit(
        int $actorId,
        string $action,
        PurchaseOrder $order,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'PURCHASE_ORDER',
            'entity_id' => $order->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
