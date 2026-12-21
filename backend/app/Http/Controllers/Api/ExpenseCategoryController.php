<?php

namespace App\\Http\\Controllers\\Api;

use App\\Http\\Controllers\\Controller;
use App\\Models\\ExpenseCategory;
use Illuminate\\Http\\JsonResponse;
use Illuminate\\Http\\Request;

class ExpenseCategoryController extends Controller
{
    /**
     * Return only the fields required by the expense form.
     * Access is gated by expense.view at the route boundary.
     */
    public function index(Request $request): JsonResponse
    {
        $categories = ExpenseCategory::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'message' => 'Kategori pengeluaran berhasil diambil.',
            'data' => $categories,
        ]);
    }
}
