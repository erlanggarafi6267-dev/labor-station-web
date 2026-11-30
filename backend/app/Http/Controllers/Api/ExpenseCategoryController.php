<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExpenseCategoryController extends Controller
{
    /**
     * Return active expense categories to users who can work with expenses.
     */
    public function index(Request $request): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $authorized = DB::transaction(function () use ($actorId): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            foreach (['expense.view', 'expense.create', 'expense.update'] as $permission) {
                if ($actor->hasPermission($permission)) {
                    return true;
                }
            }

            return false;
        });

        if (!$authorized) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk mengakses kategori pengeluaran.'
            );
        }

        $categories = ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return response()->json([
            'message' => 'Kategori pengeluaran berhasil diambil.',
            'data' => $categories,
        ]);
    }
}
