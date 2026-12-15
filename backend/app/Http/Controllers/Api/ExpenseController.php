<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:active,voided,all'],
        ]);

        $status = $validated['status'] ?? 'active';

        if ($status !== 'active' && $request->user()->role?->slug !== 'owner') {
            abort(403, 'Hanya Owner yang dapat melihat pengeluaran yang dibatalkan.');
        }

        $expenses = Expense::query()
            ->when($status === 'active', fn ($query) => $query->whereNull('voided_at'))
            ->when($status === 'voided', fn ($query) => $query->whereNotNull('voided_at'))
            ->with(['category:id,name', 'user:id,name'])
            ->when(
                !empty($validated['category_id']),
                fn ($query) => $query->where('expense_category_id', $validated['category_id'])
            )
            ->when(
                !empty($validated['date_from']),
                fn ($query) => $query->whereDate('expense_date', '>=', $validated['date_from'])
            )
            ->when(
                !empty($validated['date_to']),
                fn ($query) => $query->whereDate('expense_date', '<=', $validated['date_to'])
            )
            ->when(!empty($validated['search']), function ($query) use ($validated) {
                $search = $validated['search'];

                $query->where(function ($subQuery) use ($search) {
                    $subQuery->whereLike('description', "%{$search}%")
                        ->orWhereLike('notes', "%{$search}%");
                });
            })
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(15);

        $expenses->setCollection(
            $expenses->getCollection()->map(fn (Expense $expense) => $this->expensePayload($expense))
        );

        return response()->json([
            'message' => 'Daftar pengeluaran berhasil diambil.',
            'data' => $expenses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:' . PHP_INT_MAX],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $expense = DB::transaction(function () use ($validated, $request) {
            $category = ExpenseCategory::query()
                ->lockForUpdate()
                ->findOrFail($validated['expense_category_id']);

            if (!$category->is_active) {
                abort(422, 'Kategori pengeluaran tidak aktif.');
            }

            $expense = Expense::create([
                ...$validated,
                'user_id' => $request->user()->id,
            ]);

            $this->writeAuditLog(
                $request,
                'CREATE_EXPENSE',
                $expense,
                ['after' => $this->auditSnapshot($expense)]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil ditambahkan.',
            'data' => $this->expensePayload($expense->load(['category:id,name', 'user:id,name'])),
        ], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $expense = Expense::query()
            ->with(['category:id,name', 'user:id,name'])
            ->findOrFail($id);

        if ($expense->voided_at !== null && $request->user()->role?->slug !== 'owner') {
            abort(404);
        }

        return response()->json([
            'message' => 'Detail pengeluaran berhasil diambil.',
            'data' => $this->expensePayload($expense),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'expense_category_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:expense_categories,id',
            ],
            'description' => ['sometimes', 'required', 'string', 'max:255'],
            'amount' => ['sometimes', 'required', 'integer', 'min:1', 'max:' . PHP_INT_MAX],
            'expense_date' => ['sometimes', 'required', 'date', 'before_or_equal:today'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if ($validated === []) {
            return response()->json([
                'message' => 'Tidak ada perubahan yang dikirim.',
            ], 422);
        }

        $expense = DB::transaction(function () use ($validated, $id, $request) {
            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($expense->voided_at !== null) {
                if ($request->user()->role?->slug !== 'owner') {
                    abort(404);
                }

                abort(409, 'Pengeluaran yang sudah dibatalkan tidak dapat diubah.');
            }

            $before = $this->auditSnapshot($expense);

            if (isset($validated['expense_category_id'])) {
                $category = ExpenseCategory::query()
                    ->lockForUpdate()
                    ->findOrFail($validated['expense_category_id']);

                if (!$category->is_active) {
                    abort(422, 'Kategori pengeluaran tidak aktif.');
                }
            }

            $expense->update($validated);
            $expense->refresh();

            $this->writeAuditLog(
                $request,
                'UPDATE_EXPENSE',
                $expense,
                [
                    'before' => $before,
                    'after' => $this->auditSnapshot($expense),
                ]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil diperbarui.',
            'data' => $this->expensePayload($expense->load(['category:id,name', 'user:id,name'])),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $expense = DB::transaction(function () use ($id, $request, $validated) {
            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if ($expense->voided_at !== null) {
                if ($request->user()->role?->slug !== 'owner') {
                    abort(404);
                }

                abort(409, 'Pengeluaran ini sudah pernah dibatalkan.');
            }

            $before = $this->auditSnapshot($expense);

            // Keep the original accounting record intact. Voiding removes it
            // from active totals without destroying the evidence.
            $expense->forceFill([
                'voided_at' => now(),
                'voided_by' => $request->user()->id,
                'void_reason' => isset($validated['reason']) && trim($validated['reason']) !== ''
                    ? trim($validated['reason'])
                    : null,
            ])->save();

            $expense->refresh();

            $this->writeAuditLog(
                $request,
                'VOID_EXPENSE',
                $expense,
                [
                    'before' => $before,
                    'after' => $this->auditSnapshot($expense),
                ]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran dibatalkan. Data asli tetap disimpan untuk audit.',
            'data' => $expense->only([
                'id',
                'voided_at',
                'void_reason',
            ]),
        ]);
    }

    /**
     * Stable API allowlist: never serialize the Eloquent model or internal actor IDs.
     */
    private function expensePayload(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'description' => $expense->description,
            'amount' => $expense->amount,
            'expense_date' => $expense->expense_date?->toDateString(),
            'notes' => $expense->notes,
            'voided_at' => $expense->voided_at?->toISOString(),
            'void_reason' => $expense->void_reason,
            'created_at' => $expense->created_at?->toISOString(),
            'updated_at' => $expense->updated_at?->toISOString(),
            'category' => $expense->relationLoaded('category') && $expense->category ? [
                'id' => $expense->category->id,
                'name' => $expense->category->name,
            ] : null,
            'user' => $expense->relationLoaded('user') && $expense->user ? [
                'id' => $expense->user->id,
                'name' => $expense->user->name,
            ] : null,
        ];
    }

    private function auditSnapshot(Expense $expense): array
    {
        return [
            'expense_category_id' => $expense->expense_category_id,
            'user_id' => $expense->user_id,
            'description' => $expense->description,
            'amount' => $expense->amount,
            'expense_date' => $expense->expense_date?->toDateString(),
            'notes' => $expense->notes,
            'voided_at' => $expense->voided_at?->toISOString(),
            'voided_by' => $expense->voided_by,
            'void_reason' => $expense->void_reason,
        ];
    }

    private function writeAuditLog(
        Request $request,
        string $action,
        Expense $expense,
        array $metadata
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'EXPENSE',
            'entity_id' => $expense->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
