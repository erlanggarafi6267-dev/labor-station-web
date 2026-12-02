<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CashDrawerMovement;
use App\Models\CashierShift;
use App\Models\User;
use App\Support\CashDrawerBalance;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashierShiftController extends Controller
{
    private const MAX_CASH = 9223372036854775807;

    public function current(Request $request): JsonResponse
    {
        $actor = $this->authorizeShiftAccess($request, 'cashier_shift.view');

        $shift = CashierShift::query()
            ->with(['cashier:id,name', 'opener:id,name'])
            ->where('user_id', $actor->id)
            ->where('status', 'OPEN')
            ->first();

        return response()->json([
            'data' => $shift ? $this->shiftPayload($shift) : null,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $actor = $this->authorizeShiftAccess($request, 'cashier_shift.view');

        $validated = $request->validate([
            'status' => ['nullable', 'in:OPEN,CLOSED'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $isOwner = $actor->role?->slug === 'owner';

        $shifts = CashierShift::query()
            ->with([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
            ])
            ->when(!$isOwner, fn ($query) => $query->where('user_id', $actor->id))
            ->when(
                $isOwner && isset($validated['user_id']),
                fn ($query) => $query->where('user_id', $validated['user_id'])
            )
            ->when(
                isset($validated['status']),
                fn ($query) => $query->where('status', $validated['status'])
            )
            ->when(
                isset($validated['date_from']),
                fn ($query) => $query->whereDate('opened_at', '>=', $validated['date_from'])
            )
            ->when(
                isset($validated['date_to']),
                fn ($query) => $query->whereDate('opened_at', '<=', $validated['date_to'])
            )
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $shifts->setCollection(
            $shifts->getCollection()->map(
                fn (CashierShift $shift) => $this->shiftPayload($shift)
            )
        );

        return response()->json([
            'data' => $shifts,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $actor = $this->authorizeShiftAccess($request, 'cashier_shift.view');

        $isOwner = $actor->role?->slug === 'owner';
        $shiftQuery = CashierShift::query()
            ->with([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
                'movements' => fn ($query) => $query
                    ->with('user:id,name')
                    ->orderByDesc('movement_at')
                    ->orderByDesc('id')
                    ->limit(100),
                'payments' => fn ($query) => $query
                    ->where('method', 'CASH')
                    ->with('transaction:id,invoice_number')
                    ->orderByDesc('paid_at')
                    ->orderByDesc('id')
                    ->limit(100),
            ]);

        if (!$isOwner) {
            $shiftQuery->where('user_id', $actor->id);
        }

        // Scope the query before resolving the identifier to avoid BOLA/ID enumeration.
        $shift = $shiftQuery->findOrFail($id);

        $payload = $this->shiftPayload($shift);
        $payload['cash_payments'] = $shift->payments->map(fn ($payment) => [
            'id' => $payment->id,
            'invoice_number' => $payment->transaction?->invoice_number,
            'amount' => (int) $payment->amount,
            'paid_at' => $payment->paid_at?->toIso8601String(),
        ])->values()->all();
        $payload['cash_movements'] = $shift->movements->map(fn ($movement) => [
            'id' => $movement->id,
            'type' => $movement->type,
            'amount' => (int) $movement->amount,
            'reason' => $movement->reason,
            'movement_at' => $movement->movement_at?->toIso8601String(),
            'recorded_by' => $movement->user
                ? ['id' => $movement->user->id, 'name' => $movement->user->name]
                : null,
        ])->values()->all();

        return response()->json(['data' => $payload]);
    }

    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'opening_cash' => ['required', 'integer', 'min:0', 'max:' . self::MAX_CASH],
            'opening_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $actorId = (int) $request->user()->id;

        $shift = DB::transaction(function () use ($actorId, $validated): CashierShift {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('cashier_shift.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk membuka shift kasir.'
                );
            }

            $existing = CashierShift::query()
                ->where('user_id', $actor->id)
                ->where('status', 'OPEN')
                ->lockForUpdate()
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'shift' => ['Kamu masih memiliki shift yang terbuka. Tutup shift sebelumnya terlebih dahulu.'],
                ]);
            }

            $now = now();
            $shift = CashierShift::create([
                'user_id' => $actor->id,
                'opened_by' => $actor->id,
                'status' => 'OPEN',
                'opening_cash' => (int) $validated['opening_cash'],
                'opening_notes' => isset($validated['opening_notes'])
                    ? trim($validated['opening_notes'])
                    : null,
                'opened_at' => $now,
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CASHIER_SHIFT_OPENED',
                'entity_type' => 'CASHIER_SHIFT',
                'entity_id' => $shift->id,
                'metadata' => [
                    'opening_cash' => $shift->opening_cash,
                    'opened_at' => $now->toIso8601String(),
                ],
                'created_at' => $now,
            ]);

            return $shift->load(['cashier:id,name', 'opener:id,name']);
        }, 3);

        return response()->json([
            'message' => 'Shift kasir berhasil dibuka.',
            'data' => $this->shiftPayload($shift),
        ], 201);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'closing_cash' => ['required', 'integer', 'min:0', 'max:' . self::MAX_CASH],
            'closing_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $actorId = (int) $request->user()->id;

        $shift = DB::transaction(function () use ($actorId, $id, $validated): CashierShift {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('cashier_shift.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk menutup shift kasir.'
                );
            }

            $isOwner = $actor->role?->slug === 'owner';
            $shiftQuery = CashierShift::query()->lockForUpdate();

            if (!$isOwner) {
                $shiftQuery->where('user_id', $actor->id);
            }

            // Apply ownership scope before lookup to avoid BOLA/ID enumeration.
            $shift = $shiftQuery->findOrFail($id);

            if ($shift->status !== 'OPEN') {
                throw ValidationException::withMessages([
                    'shift' => ['Shift ini sudah ditutup.'],
                ]);
            }

            $expectedCash = $this->calculateExpectedCash($shift);
            $closingCash = (int) $validated['closing_cash'];
            $variance = $closingCash - $expectedCash;
            $now = now();

            $shift->update([
                'status' => 'CLOSED',
                'closed_by' => $actor->id,
                'closed_at' => $now,
                'closing_cash' => $closingCash,
                'expected_cash' => $expectedCash,
                'variance' => $variance,
                'closing_notes' => isset($validated['closing_notes'])
                    ? trim($validated['closing_notes'])
                    : null,
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CASHIER_SHIFT_CLOSED',
                'entity_type' => 'CASHIER_SHIFT',
                'entity_id' => $shift->id,
                'metadata' => [
                    'opening_cash' => (int) $shift->opening_cash,
                    'expected_cash' => $expectedCash,
                    'closing_cash' => $closingCash,
                    'variance' => $variance,
                    'closed_at' => $now->toIso8601String(),
                ],
                'created_at' => $now,
            ]);

            return $shift->fresh()->load([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
            ]);
        }, 3);

        return response()->json([
            'message' => 'Shift kasir berhasil ditutup.',
            'data' => $this->shiftPayload($shift),
        ]);
    }

    public function movement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:IN,OUT'],
            'amount' => ['required', 'integer', 'min:1', 'max:' . self::MAX_CASH],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'idempotency_key' => ['required', 'uuid'],
        ]);

        $reason = trim($validated['reason']);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([
                'reason' => ['Keterangan minimal 3 karakter setelah spasi dihapus.'],
            ]);
        }

        $actorId = (int) $request->user()->id;
        $idempotencyKey = strtolower($validated['idempotency_key']);

        $result = DB::transaction(function () use (
            $actorId,
            $id,
            $validated,
            $reason,
            $idempotencyKey
        ): array {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('cashier_shift.manage')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk mencatat pergerakan kas.'
                );
            }

            $isOwner = $actor->role?->slug === 'owner';
            $shiftQuery = CashierShift::query()->lockForUpdate();

            if (!$isOwner) {
                $shiftQuery->where('user_id', $actor->id);
            }

            // Apply ownership scope before lookup to avoid BOLA/ID enumeration.
            $shift = $shiftQuery->findOrFail($id);

            $amount = (int) $validated['amount'];
            $requestHash = hash('sha256', implode("\0", [
                (string) $actor->id,
                (string) $shift->id,
                $validated['type'],
                (string) $amount,
                $reason,
            ]));

            // A retry with the same key and same payload returns the original
            // ledger entry. Reusing the key for a different operation conflicts.
            $existingMovement = $shift->movements()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingMovement) {
                if (!hash_equals((string) $existingMovement->request_hash, $requestHash)) {
                    abort(409, 'Idempotency key sudah digunakan untuk pergerakan kas yang berbeda.');
                }

                return [
                    'movement' => $existingMovement,
                    'created' => false,
                ];
            }

            if ($shift->status !== 'OPEN') {
                throw ValidationException::withMessages([
                    'shift' => ['Pergerakan kas hanya dapat dicatat pada shift terbuka.'],
                ]);
            }

            $expectedCash = CashDrawerBalance::calculate($shift);

            if ($validated['type'] === 'OUT' && $amount > $expectedCash) {
                throw ValidationException::withMessages([
                    'amount' => ['Kas keluar melebihi saldo kas yang seharusnya tersedia.'],
                ]);
            }

            if ($validated['type'] === 'IN' && $amount > self::MAX_CASH - $expectedCash) {
                throw ValidationException::withMessages([
                    'amount' => ['Pergerakan kas melebihi kapasitas penyimpanan.'],
                ]);
            }

            $movement = CashDrawerMovement::create([
                'cashier_shift_id' => $shift->id,
                'user_id' => $actor->id,
                'type' => $validated['type'],
                'amount' => $amount,
                'reason' => $reason,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'movement_at' => now(),
            ]);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CASH_DRAWER_MOVEMENT_RECORDED',
                'entity_type' => 'CASHIER_SHIFT',
                'entity_id' => $shift->id,
                'metadata' => [
                    'movement_id' => $movement->id,
                    'type' => $movement->type,
                    'amount' => $movement->amount,
                    'reason' => $movement->reason,
                ],
                'created_at' => now(),
            ]);

            return [
                'movement' => $movement,
                'created' => true,
            ];
        }, 3);

        $movement = $result['movement'];

        return response()->json([
            'message' => $result['created']
                ? 'Pergerakan kas berhasil dicatat.'
                : 'Pergerakan kas sebelumnya sudah tercatat.',
            'data' => [
                'id' => $movement->id,
                'type' => $movement->type,
                'amount' => $movement->amount,
                'reason' => $movement->reason,
                'movement_at' => $movement->movement_at,
            ],
        ], $result['created'] ? 201 : 200);
    }

    private function authorizeShiftAccess(Request $request, string $permission): User
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses shift kasir.'
            );
        }

        return $actor;
    }

    private function calculateExpectedCash(CashierShift $shift): int
    {
        return CashDrawerBalance::calculate($shift);
    }

    private function shiftPayload(CashierShift $shift): array
    {
        $expectedCash = $shift->status === 'OPEN'
            ? $this->calculateExpectedCash($shift)
            : (int) $shift->expected_cash;

        return [
            'id' => $shift->id,
            'status' => $shift->status,
            'opening_cash' => (int) $shift->opening_cash,
            'opening_notes' => $shift->opening_notes,
            'opened_at' => $shift->opened_at?->toIso8601String(),
            'expected_cash' => $expectedCash,
            'closing_cash' => $shift->closing_cash === null
                ? null
                : (int) $shift->closing_cash,
            'variance' => $shift->variance === null ? null : (int) $shift->variance,
            'closing_notes' => $shift->closing_notes,
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'cashier' => $shift->relationLoaded('cashier') && $shift->cashier
                ? ['id' => $shift->cashier->id, 'name' => $shift->cashier->name]
                : null,
            'opened_by' => $shift->relationLoaded('opener') && $shift->opener
                ? ['id' => $shift->opener->id, 'name' => $shift->opener->name]
                : null,
            'closed_by' => $shift->relationLoaded('closer') && $shift->closer
                ? ['id' => $shift->closer->id, 'name' => $shift->closer->name]
                : null,
        ];
    }
}
