<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CashMovement;
use App\Models\CashShift;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashShiftController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = $this->authorizeRead($request);
        $validated = $request->validate([
            'status' => ['nullable', 'in:OPEN,CLOSED,ALL'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        $query = CashShift::query()
            ->with([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
            ])
            ->withCount('movements')
            ->when(
                $actor->role?->slug !== 'owner',
                fn ($builder) => $builder->where('cashier_id', $actor->id)
            )
            ->when(
                isset($validated['status']) && $validated['status'] !== 'ALL',
                fn ($builder) => $builder->where('status', $validated['status'])
            )
            ->when(
                isset($validated['from']),
                fn ($builder) => $builder->whereDate('opened_at', '>=', $validated['from'])
            )
            ->when(
                isset($validated['to']),
                fn ($builder) => $builder->whereDate('opened_at', '<=', $validated['to'])
            )
            ->orderByDesc('opened_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        $query->setCollection(
            $query->getCollection()->map(
                fn (CashShift $shift) => $this->shiftPayload($shift)
            )
        );

        return response()->json([
            'message' => 'Riwayat shift kasir berhasil diambil.',
            'data' => $query,
        ]);
    }

    public function current(Request $request): JsonResponse
    {
        $actor = $this->authorizeRead($request);
        $shift = CashShift::query()
            ->with(['cashier:id,name', 'opener:id,name', 'closer:id,name'])
            ->withCount('movements')
            ->where('cashier_id', $actor->id)
            ->where('status', 'OPEN')
            ->first();

        return response()->json([
            'message' => $shift
                ? 'Shift kasir aktif ditemukan.'
                : 'Tidak ada shift kasir yang sedang terbuka.',
            'data' => $shift ? $this->shiftPayload($shift) : null,
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $actor = $this->authorizeRead($request);
        $shift = CashShift::query()
            ->with([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
                'movements.recorder:id,name',
            ])
            ->withCount('movements')
            ->findOrFail($id);

        $this->assertCanViewShift($actor, $shift);

        return response()->json([
            'message' => 'Detail shift kasir berhasil diambil.',
            'data' => $this->shiftPayload($shift, true),
        ]);
    }

    public function open(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'opening_cash' => ['required', 'integer', 'min:0'],
            'opening_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $actorId = (int) $request->user()->id;
        $notes = isset($validated['opening_notes'])
            ? trim($validated['opening_notes'])
            : null;
        $notes = $notes === '' ? null : $notes;
        $openingCash = (int) $validated['opening_cash'];
        $idempotencyKey = $validated['idempotency_key'];
        $requestHash = hash('sha256', json_encode([
            'actor_id' => $actorId,
            'opening_cash' => $openingCash,
            'opening_notes' => $notes,
        ], JSON_THROW_ON_ERROR));

        try {
            $shift = DB::transaction(function () use (
                $actorId,
                $openingCash,
                $notes,
                $idempotencyKey,
                $requestHash
            ): CashShift {
                $actor = $this->lockActor($actorId, 'cash_shift.manage');

                $existing = CashShift::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (
                        (int) $existing->opened_by !== $actor->id
                        || !hash_equals($existing->request_hash, $requestHash)
                    ) {
                        abort(409, 'Idempotency key sudah digunakan untuk pembukaan shift yang berbeda.');
                    }

                    return $this->loadShift($existing->id);
                }

                $openShift = CashShift::query()
                    ->where('cashier_id', $actor->id)
                    ->where('status', 'OPEN')
                    ->lockForUpdate()
                    ->first();

                if ($openShift) {
                    abort(409, 'Kasir masih memiliki shift terbuka. Tutup shift sebelumnya terlebih dahulu.');
                }

                $shift = CashShift::create([
                    'shift_number' => 'CSH-' . Str::upper((string) Str::ulid()),
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'cashier_id' => $actor->id,
                    'opened_by' => $actor->id,
                    'opening_cash' => $openingCash,
                    'opening_notes' => $notes,
                    'status' => 'OPEN',
                    'opened_at' => now(),
                ]);

                $this->writeAudit(
                    $actor->id,
                    'CASH_SHIFT_OPENED',
                    $shift,
                    [
                        'shift_number' => $shift->shift_number,
                        'opening_cash' => $openingCash,
                    ]
                );

                return $this->loadShift($shift->id);
            }, 3);
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            if (!in_array($sqlState, ['23000', '23505'], true)) {
                throw $exception;
            }

            $existing = CashShift::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (
                !$existing
                || (int) $existing->opened_by !== $actorId
                || !hash_equals($existing->request_hash, $requestHash)
            ) {
                abort(409, 'Shift kasir sudah dibuka atau idempotency key tidak valid.');
            }

            $shift = $this->loadShift($existing->id);
        }

        return response()->json([
            'message' => 'Shift kasir berhasil dibuka.',
            'data' => $this->shiftPayload($shift, true),
        ], 201);
    }

    public function storeMovement(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'type' => ['required', 'in:IN,OUT'],
            'amount' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $actorId = (int) $request->user()->id;
        $type = $validated['type'];
        $amount = (int) $validated['amount'];
        $reason = trim($validated['reason']);

        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages([
                'reason' => ['Alasan pergerakan kas minimal 3 karakter.'],
            ]);
        }

        $idempotencyKey = $validated['idempotency_key'];
        $requestHash = hash('sha256', json_encode([
            'actor_id' => $actorId,
            'shift_id' => $id,
            'type' => $type,
            'amount' => $amount,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));

        try {
            $movement = DB::transaction(function () use (
                $actorId,
                $id,
                $type,
                $amount,
                $reason,
                $idempotencyKey,
                $requestHash
            ): CashMovement {
                $actor = $this->lockActor($actorId, 'cash_shift.manage');
                $shift = CashShift::query()->lockForUpdate()->findOrFail($id);
                $this->assertCanManageShift($actor, $shift);

                $existing = CashMovement::query()
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    if (
                        (int) $existing->recorded_by !== $actor->id
                        || (int) $existing->cash_shift_id !== $shift->id
                        || !hash_equals($existing->request_hash, $requestHash)
                    ) {
                        abort(409, 'Idempotency key sudah digunakan untuk pergerakan kas yang berbeda.');
                    }

                    return $existing;
                }

                if ($shift->status !== 'OPEN') {
                    throw ValidationException::withMessages([
                        'cash_shift' => ['Pergerakan kas hanya dapat dicatat pada shift OPEN.'],
                    ]);
                }

                $summary = $this->calculateCashSummary($shift);
                if ($type === 'OUT' && $amount > $summary['expected_cash']) {
                    throw ValidationException::withMessages([
                        'amount' => ['Pengeluaran kas melebihi saldo kas laci yang tersedia.'],
                    ]);
                }

                $movement = CashMovement::create([
                    'cash_shift_id' => $shift->id,
                    'recorded_by' => $actor->id,
                    'type' => $type,
                    'amount' => $amount,
                    'reason' => $reason,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                ]);

                $this->writeAudit(
                    $actor->id,
                    'CASH_DRAWER_MOVEMENT_RECORDED',
                    $shift,
                    [
                        'movement_id' => $movement->id,
                        'type' => $type,
                        'amount' => $amount,
                    ]
                );

                return $movement;
            }, 3);
        } catch (QueryException $exception) {
            $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
            if (!in_array($sqlState, ['23000', '23505'], true)) {
                throw $exception;
            }

            $existing = CashMovement::query()
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (
                !$existing
                || (int) $existing->recorded_by !== $actorId
                || (int) $existing->cash_shift_id !== $id
                || !hash_equals($existing->request_hash, $requestHash)
            ) {
                abort(409, 'Idempotency key sudah digunakan untuk pergerakan kas yang berbeda.');
            }

            $movement = $existing;
        }

        return response()->json([
            'message' => 'Pergerakan kas berhasil dicatat.',
            'data' => [
                'id' => $movement->id,
                'cash_shift_id' => $movement->cash_shift_id,
                'type' => $movement->type,
                'amount' => $movement->amount,
                'reason' => $movement->reason,
                'created_at' => $movement->created_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'closing_cash' => ['required', 'integer', 'min:0'],
            'closing_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $actorId = (int) $request->user()->id;
        $closingCash = (int) $validated['closing_cash'];
        $notes = isset($validated['closing_notes'])
            ? trim($validated['closing_notes'])
            : null;
        $notes = $notes === '' ? null : $notes;

        $shift = DB::transaction(function () use (
            $actorId,
            $id,
            $closingCash,
            $notes
        ): CashShift {
            $actor = $this->lockActor($actorId, 'cash_shift.manage');
            $shift = CashShift::query()->lockForUpdate()->findOrFail($id);
            $this->assertCanManageShift($actor, $shift);

            if ($shift->status === 'CLOSED') {
                if (
                    (int) $shift->closed_by === $actor->id
                    && (int) $shift->closing_cash === $closingCash
                    && $shift->closing_notes === $notes
                ) {
                    return $this->loadShift($shift->id);
                }

                abort(409, 'Shift ini sudah ditutup dengan hasil rekonsiliasi yang berbeda.');
            }

            $summary = $this->calculateCashSummary($shift);
            $expectedCash = $summary['expected_cash'];
            $variance = $closingCash - $expectedCash;

            $shift->update([
                'status' => 'CLOSED',
                'closed_by' => $actor->id,
                'closing_cash' => $closingCash,
                'expected_cash' => $expectedCash,
                'variance' => $variance,
                'closing_notes' => $notes,
                'closed_at' => now(),
            ]);

            $this->writeAudit(
                $actor->id,
                'CASH_SHIFT_CLOSED',
                $shift,
                [
                    'shift_number' => $shift->shift_number,
                    'expected_cash' => $expectedCash,
                    'closing_cash' => $closingCash,
                    'variance' => $variance,
                ]
            );

            return $this->loadShift($shift->id);
        }, 3);

        return response()->json([
            'message' => 'Shift kasir berhasil ditutup dan direkonsiliasi.',
            'data' => $this->shiftPayload($shift, true),
        ]);
    }

    private function authorizeRead(Request $request): User
    {
        $actorId = (int) $request->user()->id;

        $actor = DB::transaction(function () use ($actorId): User {
            $user = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$user->hasPermission('cash_shift.view')) {
                throw new AuthorizationException(
                    'Kamu tidak memiliki izin untuk melihat shift kasir.'
                );
            }

            return $user;
        });

        return $actor;
    }

    private function lockActor(int $actorId, string $permission): User
    {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($actorId);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengelola shift kasir.'
            );
        }

        return $actor;
    }

    private function assertCanViewShift(User $actor, CashShift $shift): void
    {
        if ($actor->role?->slug !== 'owner' && (int) $shift->cashier_id !== $actor->id) {
            throw new AuthorizationException('Kamu hanya dapat melihat shift milik sendiri.');
        }
    }

    private function assertCanManageShift(User $actor, CashShift $shift): void
    {
        if ($actor->role?->slug !== 'owner' && (int) $shift->cashier_id !== $actor->id) {
            throw new AuthorizationException('Kamu hanya dapat mengelola shift milik sendiri.');
        }
    }

    private function calculateCashSummary(CashShift $shift): array
    {
        $cashSales = $this->sumAmount(
            Payment::query()
                ->where('cash_shift_id', $shift->id)
                ->where('method', 'CASH')
        );
        $cashRefunds = $this->sumAmount(
            Refund::query()
                ->where('cash_shift_id', $shift->id)
                ->where('method', 'CASH')
        );
        $cashIn = $this->sumAmount(
            CashMovement::query()
                ->where('cash_shift_id', $shift->id)
                ->where('type', 'IN')
        );
        $cashOut = $this->sumAmount(
            CashMovement::query()
                ->where('cash_shift_id', $shift->id)
                ->where('type', 'OUT')
        );

        $expected = $this->safeAdd((int) $shift->opening_cash, $cashSales);
        $expected = $this->safeAdd($expected, $cashIn);

        if ($cashRefunds > $expected) {
            throw new \LogicException('Cash refunds exceed the available drawer balance.');
        }
        $expected -= $cashRefunds;

        if ($cashOut > $expected) {
            throw new \LogicException('Cash movements exceed the available drawer balance.');
        }
        $expected -= $cashOut;

        return [
            'opening_cash' => (int) $shift->opening_cash,
            'cash_sales' => $cashSales,
            'cash_refunds' => $cashRefunds,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'expected_cash' => $expected,
        ];
    }

    private function sumAmount($query): int
    {
        $value = (string) ($query->sum('amount') ?? 0);

        if (
            !preg_match('/\A\d+\z/', $value)
            || strlen($value) > strlen((string) PHP_INT_MAX)
            || (
                strlen($value) === strlen((string) PHP_INT_MAX)
                && strcmp($value, (string) PHP_INT_MAX) > 0
            )
        ) {
            throw new \LogicException('Cash ledger amount exceeds integer capacity.');
        }

        return (int) $value;
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > PHP_INT_MAX - $left) {
            throw new \LogicException('Cash drawer balance exceeds integer capacity.');
        }

        return $left + $right;
    }

    private function loadShift(int $id): CashShift
    {
        return CashShift::query()
            ->with([
                'cashier:id,name',
                'opener:id,name',
                'closer:id,name',
                'movements.recorder:id,name',
            ])
            ->withCount('movements')
            ->findOrFail($id);
    }

    private function shiftPayload(CashShift $shift, bool $includeMovements = false): array
    {
        $summary = $shift->status === 'CLOSED'
            ? [
                'opening_cash' => (int) $shift->opening_cash,
                'cash_sales' => $this->sumAmount(Payment::query()->where('cash_shift_id', $shift->id)->where('method', 'CASH')),
                'cash_refunds' => $this->sumAmount(Refund::query()->where('cash_shift_id', $shift->id)->where('method', 'CASH')),
                'cash_in' => $this->sumAmount(CashMovement::query()->where('cash_shift_id', $shift->id)->where('type', 'IN')),
                'cash_out' => $this->sumAmount(CashMovement::query()->where('cash_shift_id', $shift->id)->where('type', 'OUT')),
                'expected_cash' => (int) $shift->expected_cash,
            ]
            : $this->calculateCashSummary($shift);

        $payload = [
            'id' => $shift->id,
            'shift_number' => $shift->shift_number,
            'status' => $shift->status,
            'cashier' => $shift->relationLoaded('cashier') && $shift->cashier
                ? ['id' => $shift->cashier->id, 'name' => $shift->cashier->name]
                : null,
            'opened_by' => $shift->relationLoaded('opener') && $shift->opener
                ? ['id' => $shift->opener->id, 'name' => $shift->opener->name]
                : null,
            'closed_by' => $shift->relationLoaded('closer') && $shift->closer
                ? ['id' => $shift->closer->id, 'name' => $shift->closer->name]
                : null,
            'opened_at' => $shift->opened_at?->toIso8601String(),
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'opening_notes' => $shift->opening_notes,
            'closing_notes' => $shift->closing_notes,
            'closing_cash' => $shift->closing_cash,
            'variance' => $shift->variance,
            'movement_count' => (int) ($shift->movements_count ?? 0),
            ...$summary,
        ];

        if ($includeMovements && $shift->relationLoaded('movements')) {
            $payload['movements'] = $shift->movements->map(
                fn (CashMovement $movement): array => [
                    'id' => $movement->id,
                    'type' => $movement->type,
                    'amount' => $movement->amount,
                    'reason' => $movement->reason,
                    'recorded_by' => $movement->relationLoaded('recorder') && $movement->recorder
                        ? ['id' => $movement->recorder->id, 'name' => $movement->recorder->name]
                        : null,
                    'created_at' => $movement->created_at?->toIso8601String(),
                ]
            )->values()->all();
        }

        return $payload;
    }

    private function writeAudit(
        int $actorId,
        string $action,
        CashShift $shift,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $actorId,
            'action' => $action,
            'entity_type' => 'CASH_SHIFT',
            'entity_id' => $shift->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
