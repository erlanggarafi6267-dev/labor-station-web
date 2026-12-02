<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends Controller
{
    private const PHONE_E164_PATTERN = '/\\A\\+[1-9][0-9]{7,14}\\z/';

    public function index(Request $request): JsonResponse
    {
        $actor = $this->authorizeCustomerAccess($request, 'customer.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,inactive,all'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $customers = Customer::query()
            ->select([
                'id',
                'name',
                'phone_e164',
                'email',
                'is_active',
                'created_by',
                'created_at',
                'updated_at',
            ])
            ->withCount('transactions')
            ->when(
                isset($validated['search']) && $validated['search'] !== '',
                function ($query) use ($validated) {
                    $pattern = '%' . mb_strtolower($validated['search']) . '%';

                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(name) LIKE ?', [$pattern])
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
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $customers->getCollection()->transform(
            fn (Customer $customer) => $this->customerPayload($customer, false)
        );

        return response()->json([
            'message' => 'Daftar pelanggan berhasil diambil.',
            'data' => $customers,
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->authorizeCustomerAccess($request, 'customer.view');

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $customers = Customer::query()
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

        return response()->json([
            'data' => $customers,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $this->authorizeCustomerAccess($request, 'customer.view');

        $customer = Customer::query()
            ->withCount('transactions')
            ->findOrFail($id);

        return response()->json([
            'message' => 'Detail pelanggan berhasil diambil.',
            'data' => $this->customerPayload($customer, true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizeContactInput($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone_e164' => [
                'nullable',
                'string',
                'max:16',
                function ($attribute, $value, $fail) {
                    if (
                        $value !== null
                        && !preg_match(self::PHONE_E164_PATTERN, $value)
                    ) {
                        $fail('Nomor telepon harus menggunakan format E.164, misalnya +6281234567890.');
                    }
                },
                Rule::unique('customers', 'phone_e164'),
            ],
            'email' => [
                'nullable',
                'email',
                'max:254',
                Rule::unique('customers', 'email'),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $actorId = (int) $request->user()->id;

        $customer = DB::transaction(function () use ($validated, $actorId): Customer {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('customer.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola pelanggan.'
                );
            }

            $customer = Customer::create([
                'name' => trim($validated['name']),
                'phone_e164' => $validated['phone_e164'] ?? null,
                'email' => $validated['email'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => true,
                'created_by' => $actor->id,
            ]);

            $this->writeAuditLog(
                $actor->id,
                'CREATE_CUSTOMER',
                $customer,
                ['changed_fields' => array_keys($validated)]
            );

            return $customer->loadCount('transactions');
        }, 3);

        return response()->json([
            'message' => 'Pelanggan berhasil ditambahkan.',
            'data' => $this->customerPayload($customer, true),
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->normalizeContactInput($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'phone_e164' => [
                'sometimes',
                'nullable',
                'string',
                'max:16',
                'regex:' . self::PHONE_E164_PATTERN,
                Rule::unique('customers', 'phone_e164')->ignore($id),
            ],
            'email' => [
                'sometimes',
                'nullable',
                'email',
                'max:254',
                Rule::unique('customers', 'email')->ignore($id),
            ],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if ($validated === []) {
            throw ValidationException::withMessages([
                'customer' => ['Tidak ada perubahan pelanggan yang dikirim.'],
            ]);
        }

        $actorId = (int) $request->user()->id;

        $customer = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Customer {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('customer.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengelola pelanggan.'
                );
            }

            $customer = Customer::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $changes = $validated;
            if (array_key_exists('name', $changes)) {
                $changes['name'] = trim($changes['name']);
            }

            $customer->update($changes);

            $this->writeAuditLog(
                $actor->id,
                'UPDATE_CUSTOMER',
                $customer,
                ['changed_fields' => array_keys($changes)]
            );

            return $customer->fresh()->loadCount('transactions');
        }, 3);

        return response()->json([
            'message' => 'Data pelanggan berhasil diperbarui.',
            'data' => $this->customerPayload($customer, true),
        ]);
    }

    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $actorId = (int) $request->user()->id;

        $customer = DB::transaction(function () use (
            $validated,
            $actorId,
            $id
        ): Customer {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('customer.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mengubah status pelanggan.'
                );
            }

            $customer = Customer::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $isActive = (bool) $validated['is_active'];
            if ((bool) $customer->is_active !== $isActive) {
                $customer->update(['is_active' => $isActive]);

                $this->writeAuditLog(
                    $actor->id,
                    $isActive ? 'ACTIVATE_CUSTOMER' : 'DEACTIVATE_CUSTOMER',
                    $customer,
                    ['is_active' => $isActive]
                );
            }

            return $customer->fresh()->loadCount('transactions');
        }, 3);

        return response()->json([
            'message' => 'Status pelanggan berhasil diperbarui.',
            'data' => $this->customerPayload($customer, true),
        ]);
    }

    private function authorizeCustomerAccess(
        Request $request,
        string $permission
    ): User {
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses data pelanggan.'
            );
        }

        return $actor;
    }

    private function normalizeContactInput(Request $request): void
    {
        $normalized = [];

        if ($request->exists('name')) {
            $name = $request->input('name');
            $normalized['name'] = is_string($name) ? trim($name) : $name;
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

    private function customerPayload(Customer $customer, bool $includeNotes): array
    {
        $payload = [
            'id' => $customer->id,
            'name' => $customer->name,
            'phone_e164' => $customer->phone_e164,
            'email' => $customer->email,
            'is_active' => (bool) $customer->is_active,
            'transaction_count' => (int) ($customer->transactions_count ?? 0),
            'created_at' => $customer->created_at?->toIso8601String(),
            'updated_at' => $customer->updated_at?->toIso8601String(),
        ];

        if ($includeNotes) {
            $payload['notes'] = $customer->notes;
        }

        return $payload;
    }

    private function writeAuditLog(
        int $actorId,
        string $action,
        Customer $customer,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'CUSTOMER',
            'entity_id' => $customer->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
