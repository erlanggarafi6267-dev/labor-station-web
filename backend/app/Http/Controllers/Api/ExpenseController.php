<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ExpenseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', Rule::when($request->filled('date_from'), ['after_or_equal:date_from'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $expenses = Expense::query()
            ->with(['category', 'user:id,name'])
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
                    $pattern = '%' . mb_strtolower($search) . '%';

                    $subQuery->whereRaw('LOWER(description) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(notes) LIKE ?', [$pattern]);
                });
            })
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15);

        return response()->json([
            'message' => 'Daftar pengeluaran berhasil diambil.',
            'data' => $expenses,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'expense_category_id' => [
                'required',
                'integer',
                'exists:expense_categories,id',
            ],
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'expense_date' => ['required', 'date'],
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

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'EXPENSE_CREATED',
                'entity_type' => 'EXPENSE',
                'entity_id' => $expense->id,
                'metadata' => [
                    'expense_category_id' => $expense->expense_category_id,
                    'amount' => (int) $expense->amount,
                    'expense_date' => $expense->expense_date->toDateString(),
                ],
                'created_at' => now(),
            ]);

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil ditambahkan.',
            // Update permission does not implicitly grant read access to financial details.
            'data' => [
                'id' => $expense->id,
            ],
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        $expense = Expense::with(['category', 'user:id,name'])->findOrFail($id);

        return response()->json([
            'message' => 'Detail pengeluaran berhasil diambil.',
            'data' => $expense,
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
            'amount' => ['sometimes', 'required', 'integer', 'min:1', 'max:'.PHP_INT_MAX],
            'expense_date' => ['sometimes', 'required', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if ($validated === []) {
            return response()->json([
                'message' => 'Tidak ada perubahan pengeluaran yang dikirim.',
            ], 422);
        }

        $expense = DB::transaction(function () use ($validated, $id, $request) {
            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (isset($validated['expense_category_id'])) {
                $category = ExpenseCategory::query()
                    ->lockForUpdate()
                    ->findOrFail($validated['expense_category_id']);

                if (!$category->is_active) {
                    abort(422, 'Kategori pengeluaran tidak aktif.');
                }
            }

            $before = [
                'expense_category_id' => $expense->expense_category_id,
                'amount' => (int) $expense->amount,
                'expense_date' => $expense->expense_date->toDateString(),
            ];

            $expense->update($validated);
            $expense->refresh();

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'EXPENSE_UPDATED',
                'entity_type' => 'EXPENSE',
                'entity_id' => $expense->id,
                'metadata' => [
                    'before' => $before,
                    'after' => [
                        'expense_category_id' => $expense->expense_category_id,
                        'amount' => (int) $expense->amount,
                        'expense_date' => $expense->expense_date->toDateString(),
                    ],
                ],
                'created_at' => now(),
            ]);

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil diperbarui.',
            'data' => $expense->load(['category', 'user:id,name']),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        DB::transaction(function () use ($id, $request) {
            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            AuditLog::create([
                'user_id' => $request->user()->id,
                'action' => 'EXPENSE_DELETED',
                'entity_type' => 'EXPENSE',
                'entity_id' => $expense->id,
                'metadata' => [
                    'expense_category_id' => $expense->expense_category_id,
                    'amount' => (int) $expense->amount,
                    'expense_date' => $expense->expense_date->toDateString(),
                ],
                'created_at' => now(),
            ]);

            $expense->delete();
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil dihapus.',
        ]);
    }
}
