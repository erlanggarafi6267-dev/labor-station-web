<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductCatalogController extends Controller
{
    /**
     * Menampilkan katalog produk berdasarkan channel penjualan.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_channel' => [
                'required',
                'in:OFFLINE,GRABFOOD',
            ],
            'search' => [
                'nullable',
                'string',
                'max:150',
            ],
            'category_id' => [
                'nullable',
                'integer',
                'exists:categories,id',
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $channel = $validated['sales_channel'];

        $availabilityColumn = $channel === 'OFFLINE'
            ? 'offline_status'
            : 'grabfood_status';

        $products = Product::query()
            ->select([
                'id',
                'category_id',
                'name',
                'sku',
                'temperature_options',
            ])
            ->where('is_active', true)
            ->where($availabilityColumn, 'AVAILABLE')
            ->whereHas('category', function ($query) {
                $query->where('is_active', true);
            })
            // Filter missing/inactive channel prices before pagination so
            // page totals and visible product counts stay consistent.
            ->whereHas('prices', function ($query) use ($channel) {
                $query
                    ->where('sales_channel', $channel)
                    ->where('is_active', true);
            })
            ->with([
                'category:id,name,slug',
                'prices' => function ($query) use ($channel) {
                    $query
                        ->where('sales_channel', $channel)
                        ->where('is_active', true)
                        ->select([
                            'id',
                            'product_id',
                            'sales_channel',
                            'price',
                        ]);
                },
            ])
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $query->where(function ($subQuery) use ($search) {
                        $pattern = '%' . mb_strtolower($search) . '%';

                        $subQuery
                            ->whereRaw('LOWER(name) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(sku) LIKE ?', [$pattern]);
                    });
                }
            )
            ->when(
                !empty($validated['category_id']),
                fn ($query) => $query->where(
                    'category_id',
                    $validated['category_id']
                )
            )
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 50)
            ->withQueryString();

        return response()->json([
            'message' => 'Katalog produk berhasil diambil.',
            'data' => [
                'sales_channel' => $channel,
                'total' => $products->total(),
                'products' => $products->getCollection()->values(),
                'pagination' => [
                    'current_page' => $products->currentPage(),
                    'per_page' => $products->perPage(),
                    'last_page' => $products->lastPage(),
                    'total' => $products->total(),
                ],
            ],
        ]);
    }
}
