<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeSupplierAccess($request, 'supplier.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $suppliers = Supplier::query()
            ->withCount('stockReceipts')
            ->when(
                isset($validated['search']) && $validated['search'] !== '',
                function ($query) use ($validated) {
                    $pattern = '%' . mb_strtolower($validated['search']) . '%';
                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(name) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(contact_person) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(email) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(phone_e164) LIKE ?', [$pattern]);
                    });
                }
            )
            ->when(
                ($validated['status'] ?? 'active') !== 'all',
                fn ($query) => $query->where(
                    'is_active',
                    ($validated['status'] ?? 'active') === 'active'
                )
            )
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 50)
            ->withQueryString();

        $suppliers->getCollection()->transform(
            fn (Supplier $supplier) => $this->supplierPayload($supplier, false)
        );

        return response()->json([
            'message' => 'Daftar pemasok berhasil diambil.',
            'data' => $suppliers,
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->authorizeSupplierAccess($request, 'supplier.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $suppliers = Supplier::query()
            ->select(['id', 'name'])
            ->where('is_active', true)
            ->when(
                isset($validated['search']) && $validated['search'] !== '',
                function ($query) use ($validated) {
                    $pattern = '%' . mb_strtolower($validated['search']) . '%';
                    $query->whereRaw('LOWER(name) LIKE ?', [$pattern]);
                }
            )
            ->orderBy('name')
            ->limit(100)
            ->get();

        return response()->json(['data' => $suppliers]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $actor = $this->authorizeSupplierAccess($request, 'supplier.view');

        $supplier = Supplier::query()
            ->withCount('stockReceipts')
            ->findOrFail($id);

        return response()->json([
            'data' => $this->supplierPayload(
                $supplier,
                $actor->hasPermission('supplier.manage')
            ),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        // Authorize before uniqueness validation so unauthorized callers cannot
        // probe whether supplier contact details already exist.
        $this->authorizeSupplierAccess($request, 'supplier.manage');
        $this->normalizeInput($request);
        $validated = $this->validateSupplierInput($request);
        $actorId = (int) $request->user()->id;

        $supplier = DB::transaction(function () use ($validated, $actorId): Supplier {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('supplier.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola pemasok.'
                );
            }

            $supplier = Supplier::create([
                ...$validated,
                'is_active' => true,
                'created_by' => $actor->id,
            ]);

            $this->writeAuditLog(
                $actor->id,
                'CREATE_SUPPLIER',
                $supplier,
                ['changed_fields' => array_keys($validated)]
            );

            return $supplier->loadCount('stockReceipts');
        }, 3);

        return response()->json([
            'message' => 'Pemasok berhasil ditambahkan.',
            'data' => $this->supplierPayload($supplier, true),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        // Do not expose field-level validation or uniqueness state to viewers.
        $this->authorizeSupplierAccess($request, 'supplier.manage');
        $this->normalizeInput($request);
        $validated = $this->validateSupplierInput($request, $id, true);

        if ($validated === []) {
            throw ValidationException::withMessages([
                'supplier' => ['Tidak ada perubahan pemasok yang dikirim.'],
            ]);
        }

        $actorId = (int) $request->user()->id;

        $supplier = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Supplier {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('supplier.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola pemasok.'
                );
            }

            $supplier = Supplier::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (
                isset($validated['name'])
                && $validated['name'] !== $supplier->name
                && PurchaseOrder::query()
                    ->where('supplier_id', $supplier->id)
                    ->where('status', '<>', 'DRAFT')
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'name' => [
                        'Nama pemasok tidak dapat diubah setelah purchase order disetujui. Buat pemasok baru untuk menjaga histori.',
                    ],
                ]);
            }

            $supplier->update($validated);

            $this->writeAuditLog(
                $actor->id,
                'UPDATE_SUPPLIER',
                $supplier,
                ['changed_fields' => array_keys($validated)]
            );

            return $supplier->fresh()->loadCount('stockReceipts');
        }, 3);

        return response()->json([
            'message' => 'Data pemasok berhasil diperbarui.',
            'data' => $this->supplierPayload($supplier, true),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $this->authorizeSupplierAccess($request, 'supplier.manage');
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $actorId = (int) $request->user()->id;

        $supplier = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Supplier {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('supplier.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengubah status pemasok.'
                );
            }

            $supplier = Supplier::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $isActive = (bool) $validated['is_active'];
            if ((bool) $supplier->is_active !== $isActive) {
                $supplier->update(['is_active' => $isActive]);

                $this->writeAuditLog(
                    $actor->id,
                    $isActive ? 'ACTIVATE_SUPPLIER' : 'DEACTIVATE_SUPPLIER',
                    $supplier,
                    ['is_active' => $isActive]
                );
            }

            return $supplier->fresh()->loadCount('stockReceipts');
        }, 3);

        return response()->json([
            'message' => 'Status pemasok berhasil diperbarui.',
            'data' => $this->supplierPayload($supplier, true),
        ]);
    }

    private function validateSupplierInput(
        Request $request,
        ?int $ignoreId = null,
        bool $isUpdate = false
    ): array {
        $phoneUnique = Rule::unique('suppliers', 'phone_e164');
        $emailUnique = Rule::unique('suppliers', 'email');

        if ($ignoreId !== null) {
            $phoneUnique->ignore($ignoreId);
            $emailUnique->ignore($ignoreId);
        }

        return $request->validate([
            'name' => $isUpdate
                ? ['sometimes', 'required', 'string', 'max:150']
                : ['required', 'string', 'max:150'],
            'contact_person' => ['sometimes', 'nullable', 'string', 'max:150'],
            'phone_e164' => [
                'sometimes',
                'nullable',
                'string',
                'max:16',
                function ($attribute, $value, $fail) {
                    if (
                        $value !== null
                        && !preg_match('/^\+[1-9][0-9]{7,14}$/D', $value)
                    ) {
                        $fail('Nomor telepon harus menggunakan format E.164, misalnya +6281234567890.');
                    }
                },
                $phoneUnique,
            ],
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:254',
                $emailUnique,
            ],
            'address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
    }

    private function normalizeInput(Request $request): void
    {
        $normalized = [];

        foreach (['name', 'contact_person', 'address', 'notes'] as $field) {
            if ($request->exists($field)) {
                $value = $request->input($field);
                $normalized[$field] = is_string($value) ? trim($value) : $value;
            }
        }

        if ($request->exists('phone_e164')) {
            $phone = $request->input('phone_e164');
            $normalized['phone_e164'] = is_string($phone) && trim($phone) !== ''
                ? trim($phone)
                : null;
        }

        if ($request->exists('email')) {
            $email = $request->input('email');
            $normalized['email'] = is_string($email) && trim($email) !== ''
                ? mb_strtolower(trim($email))
                : null;
        }

        $request->merge($normalized);
    }

    private function authorizeSupplierAccess(
        Request $request,
        string $permission
    ): User {
        $actorId = (int) $request->user()->id;

        $actor = DB::transaction(function () use ($actorId, $permission): User {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission($permission)) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengakses data pemasok.'
                );
            }

            return $actor;
        });

        return $actor;
    }

    private function supplierPayload(Supplier $supplier, bool $includePrivate): array
    {
        $payload = [
            'id' => $supplier->id,
            'name' => $supplier->name,
            'contact_person' => $supplier->contact_person,
            'phone_e164' => $supplier->phone_e164,
            'email' => $supplier->email,
            'is_active' => (bool) $supplier->is_active,
            'stock_receipt_count' => (int) ($supplier->stock_receipts_count ?? 0),
            'created_at' => $supplier->created_at?->toIso8601String(),
            'updated_at' => $supplier->updated_at?->toIso8601String(),
        ];

        if ($includePrivate) {
            $payload['address'] = $supplier->address;
            $payload['notes'] = $supplier->notes;
        }

        return $payload;
    }

    private function writeAuditLog(
        int $actorId,
        string $action,
        Supplier $supplier,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'SUPPLIER',
            'entity_id' => $supplier->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
