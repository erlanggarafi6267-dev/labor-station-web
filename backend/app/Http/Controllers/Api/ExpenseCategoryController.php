<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExpenseCategory;
use Illuminate\Http\JsonResponse;

class ExpenseCategoryController extends Controller
{
    /**
     * Return active categories that can be assigned to an expense.
     */
    public function index(): JsonResponse
    {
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
