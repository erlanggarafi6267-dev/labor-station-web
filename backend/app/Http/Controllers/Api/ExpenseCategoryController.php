<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    /**
     * Return active categories that can be assigned to an expense.
     */
    public function index(Request $request): JsonResponse
    {
        // Enforce persisted permission in the controller as well as route middleware.
        $actor = User::query()->with('role')->findOrFail($request->user()->id);
        if (!$actor->hasPermission('expense.view')) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk melihat kategori pengeluaran.'
            );
        }

        $categories = ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'description',
            ]);

        return response()->json([
            'message' => 'Kategori pengeluaran berhasil diambil.',
            'data' => $categories,
        ]);
    }
}
