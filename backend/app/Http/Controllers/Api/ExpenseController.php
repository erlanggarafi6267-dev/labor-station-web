<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    /**
     * Menampilkan daftar pengeluaran.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeExpensePermission($request, 'expense.view');

        $validated = $request->validate([
            'category_id' => [
                'nullable',
                'integer',
                'exists:expense_categories,id',
            ],
            'date_from' => [
                'nullable',
                'date',
            ],
            'date_to' => [
                'nullable',
                'date',
                'after_or_equal:date_from',
            ],
            'search' => [
                'nullable',
                'string',
                'max:100',
            ],
        ]);

        $expenses = Expense::query()
            ->with(['category:id,name,slug', 'user:id,name'])
            ->when(
                !empty($validated['category_id']),
                fn ($query) => $query->where(
                    'expense_category_id',
                    $validated['category_id']
                )
            )
            ->when(
                !empty($validated['date_from']),
                fn ($query) => $query->whereDate(
                    'expense_date',
                    '>=',
                    $validated['date_from']
                )
            )
            ->when(
                !empty($validated['date_to']),
                fn ($query) => $query->whereDate(
                    'expense_date',
                    '<=',
                    $validated['date_to']
                )
            )
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $query->where(function ($subQuery) use ($search) {
                        $pattern = "%{$search}%";

                        $subQuery
                            ->whereRaw(
                                'LOWER(description) LIKE LOWER(?)',
                                [$pattern]
                            )
                            ->orWhereRaw(
                                'LOWER(notes) LIKE LOWER(?)',
                                [$pattern]
                            );
                    });
                }
            )
            ->orderByDesc('expense_date')
            ->orderByDesc('id')
            ->paginate(15);

        $expenses->setCollection(
            $expenses->getCollection()->map(
                fn (Expense $expense) => $this->expensePayload($expense)
            )
        );

        return response()->json([
            'message' => 'Daftar pengeluaran berhasil diambil.',
            'data' => $expenses,
        ]);
    }

    /**
     * Menambahkan pengeluaran baru.
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeExpensePermission($request, 'expense.create');

        $validated = $request->validate([
            'expense_category_id' => [
                'required',
                'integer',
                'exists:expense_categories,id',
            ],
            'description' => [
                'required',
                'string',
                'max:255',
            ],
            'amount' => [
                'required',
                'integer',
                'min:1',
                'max:' . PHP_INT_MAX,
            ],
            'expense_date' => [
                'required',
                'date',
            ],
            'notes' => [
                'nullable',
                'string',
                'max:5000',
            ],
        ]);

        $expense = DB::transaction(function () use (
            $validated,
            $request
        ) {
            $this->assertExpensePermissionInTransaction($request, 'expense.create');

            $category = ExpenseCategory::query()
                ->lockForUpdate()
                ->findOrFail($validated['expense_category_id']);

            if (!$category->is_active) {
                throw ValidationException::withMessages([
                    'expense_category_id' => [
                        'Kategori pengeluaran tidak aktif.',
                    ],
                ]);
            }

            $expense = Expense::create([
                ...$validated,
                'user_id' => $request->user()->id,
            ]);

            $this->writeAuditLog(
                $request,
                'CREATE_EXPENSE',
                $expense,
                [
                    'after' => $this->expenseSnapshot($expense),
                ]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil ditambahkan.',
            'data' => $this->expensePayload(
                $expense->load(['category:id,name,slug', 'user:id,name'])
            ),
        ], 201);
    }

    /**
     * Menampilkan detail pengeluaran.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeExpensePermission($request, 'expense.view');

        $expense = Expense::with([
            'category:id,name,slug',
            'user:id,name',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail pengeluaran berhasil diambil.',
            'data' => $this->expensePayload($expense),
        ]);
    }

    /**
     * Memperbarui pengeluaran.
     */
    public function update(
        Request $request,
        string $id
    ): JsonResponse {
        $this->authorizeExpensePermission($request, 'expense.update');

        $validated = $request->validate([
            'expense_category_id' => [
                'sometimes',
                'required',
                'integer',
                'exists:expense_categories,id',
            ],
            'description' => [
                'sometimes',
                'required',
                'string',
                'max:255',
            ],
            'amount' => [
                'sometimes',
                'required',
                'integer',
                'min:1',
                'max:' . PHP_INT_MAX,
            ],
            'expense_date' => [
                'sometimes',
                'required',
                'date',
            ],
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],
        ]);

        if (empty($validated)) {
            return response()->json([
                'message' => 'Tidak ada perubahan pengeluaran yang dikirim.',
            ], 422);
        }

        $expense = DB::transaction(function () use (
            $validated,
            $request,
            $id
        ) {
            $this->assertExpensePermissionInTransaction($request, 'expense.update');

            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            if (isset($validated['expense_category_id'])) {
                $category = ExpenseCategory::query()
                    ->lockForUpdate()
                    ->findOrFail(
                        $validated['expense_category_id']
                    );

                if (!$category->is_active) {
                    throw ValidationException::withMessages([
                        'expense_category_id' => [
                            'Kategori pengeluaran tidak aktif.',
                        ],
                    ]);
                }
            }

            $before = $this->expenseSnapshot($expense);

            $expense->update($validated);

            $expense->refresh();

            $after = $this->expenseSnapshot($expense);

            $this->writeAuditLog(
                $request,
                'UPDATE_EXPENSE',
                $expense,
                [
                    'before' => $before,
                    'after' => $after,
                ]
            );

            return $expense;
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil diperbarui.',
            'data' => $this->expensePayload(
                $expense->load(['category:id,name,slug', 'user:id,name'])
            ),
        ]);
    }

    /**
     * Menghapus pengeluaran.
     */
    public function destroy(
        Request $request,
        string $id
    ): JsonResponse {
        $this->authorizeExpensePermission($request, 'expense.delete');

        DB::transaction(function () use ($request, $id) {
            $this->assertExpensePermissionInTransaction($request, 'expense.delete');

            $expense = Expense::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $before = $this->expenseSnapshot($expense);

            $this->writeAuditLog(
                $request,
                'DELETE_EXPENSE',
                $expense,
                [
                    'before' => $before,
                ]
            );

            $expense->delete();
        });

        return response()->json([
            'message' => 'Pengeluaran berhasil dihapus.',
        ]);
    }

    /**
     * Membentuk kontrak API pengeluaran dari allowlist eksplisit.
     */
    private function expensePayload(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'expense_category_id' => $expense->expense_category_id,
            'user_id' => $expense->user_id,
            'description' => $expense->description,
            'amount' => $expense->amount,
            'expense_date' => $expense->expense_date?->toDateString(),
            'notes' => $expense->notes,
            'category' => $expense->category ? [
                'id' => $expense->category->id,
                'name' => $expense->category->name,
                'slug' => $expense->category->slug,
            ] : null,
            'user' => $expense->user ? [
                'id' => $expense->user->id,
                'name' => $expense->user->name,
            ] : null,
        ];
    }

    /**
     * Membuat snapshot data pengeluaran untuk audit log.
     */
    private function expenseSnapshot(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'expense_category_id' => $expense->expense_category_id,
            'user_id' => $expense->user_id,
            'description' => $expense->description,
            'amount' => (int) $expense->amount,
            'expense_date' => $expense->expense_date->toDateString(),
            'notes' => $expense->notes,
        ];
    }

    /**
     * Mencatat aktivitas pengeluaran.
     */
    private function writeAuditLog(
        Request $request,
        string $action,
        Expense $expense,
        array $metadata = []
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

    /**
     * Memastikan permission tetap berlaku sampai operasi tulis selesai.
     * Pemanggil wajib berada di dalam DB::transaction().
     */
    private function assertExpensePermissionInTransaction(
        Request $request,
        string $permission
    ): void {
        $actor = User::query()
            ->with('role')
            ->lockForUpdate()
            ->findOrFail($request->user()->id);

        if (!$actor->hasPermission($permission)) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses pengeluaran.'
            );
        }
    }

    /**
     * Revalidasi permission pengeluaran dari identitas user di database.
     */
    private function authorizeExpensePermission(
        Request $request,
        string $permission
    ): void {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use (
            $actorId,
            $permission
        ): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->hasPermission($permission);
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses pengeluaran.'
            );
        }
    }
}
