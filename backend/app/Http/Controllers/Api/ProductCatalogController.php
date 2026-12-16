<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductCatalogController extends Controller
{
    /**
     * Menampilkan katalog produk berdasarkan channel penjualan.
     */
    public function index(Request $request): JsonResponse
    {
        // Enforce the current persisted permission independently of route middleware.
        $actor = User::query()->with('role')->findOrFail((int) $request->user()->id);
        if (!$actor->hasPermission('product.view')) {
            throw new AuthorizationException(
                'Kamu tidak memiliki izin untuk melihat katalog produk.'
            );
        }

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
        ]);

        $channel = $validated['sales_channel'];

        $availabilityColumn = $channel === 'OFFLINE'
            ? 'offline_status'
            : 'grabfood_status';

        $products = Product::query()
            ->where('is_active', true)
            ->where($availabilityColumn, 'AVAILABLE')
            ->whereHas('category', function ($query) {
                $query->where('is_active', true);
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

                    $pattern = '%' . mb_strtolower($search) . '%';

                    $query->where(function ($subQuery) use ($pattern) {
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
            ->get();

        // Produk tanpa harga aktif untuk channel ini tidak ditampilkan.
        $products = $products
            ->filter(fn ($product) => $product->prices->isNotEmpty())
            ->values();

        return response()->json([
            'message' => 'Katalog produk berhasil diambil.',
            'data' => [
                'sales_channel' => $channel,
                'total' => $products->count(),
                'products' => $products,
            ],
        ]);
    }
}