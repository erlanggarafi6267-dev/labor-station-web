<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductManagementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'status' => ['nullable', Rule::in(['active', 'inactive', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $products = Product::query()
            ->with([
                'category:id,name,slug',
                'prices:id,product_id,sales_channel,price,is_active',
            ])
            ->when(!empty($validated['search']), function ($query) use ($validated) {
                $search = $validated['search'];
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('name', 'ILIKE', "%{$search}%")
                        ->orWhere('sku', 'ILIKE', "%{$search}%");
                });
            })
            ->when(
                !empty($validated['category_id']),
                fn ($query) => $query->where('category_id', $validated['category_id'])
            )
            ->when(
                ($validated['status'] ?? 'active') !== 'all',
                fn ($query) => $query->where(
                    'is_active',
                    ($validated['status'] ?? 'active') === 'active'
                )
            )
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        return response()->json([
            'message' => 'Daftar produk berhasil diambil.',
            'data' => $products,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $product = Product::with(['category', 'prices'])->findOrFail($id);

        return response()->json([
            'message' => 'Detail produk berhasil diambil.',
            'data' => $product,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:150'],
            'sku' => ['nullable', 'string', 'max:50', 'unique:products,sku'],
            'description' => ['nullable', 'string'],
            'image_path' => ['nullable', 'string', 'max:255'],
            'temperature_options' => ['nullable', 'array'],
            'temperature_options.*' => ['string', 'distinct', Rule::in(['HOT', 'ICED'])],
            'offline_status' => ['required', Rule::in(['AVAILABLE', 'UNAVAILABLE'])],
            'grabfood_status' => ['required', Rule::in(['AVAILABLE', 'UNAVAILABLE'])],
            'prices' => ['required', 'array', 'min:1', 'max:2'],
            'prices.*.sales_channel' => ['required', Rule::in(['OFFLINE', 'GRABFOOD']), 'distinct'],
            'prices.*.price' => ['required', 'integer', 'min:1'],
        ]);

        $product = DB::transaction(function () use ($validated, $request) {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($validated['category_id']);

            if (!$category->is_active) {
                abort(422, 'Kategori yang dipilih tidak aktif.');
            }

            $prices = collect($validated['prices']);
            $priceErrors = $this->validateAvailableChannelPrices(
                $validated['offline_status'],
                $validated['grabfood_status'],
                $prices
            );

            if ($priceErrors !== []) {
                throw \Illuminate\Validation\ValidationException::withMessages($priceErrors);
            }

            $product = Product::create([
                'category_id' => $validated['category_id'],
                'name' => $validated['name'],
                'slug' => $this->generateProductSlug($validated['name']),
                'sku' => $validated['sku'] ?? null,
                'description' => $validated['description'] ?? null,
                'image_path' => $validated['image_path'] ?? null,
                'temperature_options' => $validated['temperature_options'] ?? null,
                'offline_status' => $validated['offline_status'],
                'grabfood_status' => $validated['grabfood_status'],
                'is_active' => true,
            ]);

            foreach ($prices as $price) {
                $channel = $price['sales_channel'];
                $status = $channel === 'OFFLINE'
                    ? $validated['offline_status']
                    : $validated['grabfood_status'];

                ProductPrice::create([
                    'product_id' => $product->id,
                    'sales_channel' => $channel,
                    'price' => $price['price'],
                    'is_active' => $status === 'AVAILABLE',
                ]);
            }

            $this->writeAuditLog($request, 'CREATE_PRODUCT', $product, [
                'name' => $product->name,
                'sku' => $product->sku,
                'prices' => $prices->values()->all(),
                'offline_status' => $product->offline_status,
                'grabfood_status' => $product->grabfood_status,
            ]);

            return $product->load(['category', 'prices']);
        });

        return response()->json([
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $product,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $fieldPermissions = [
            'product.update' => [
                'category_id', 'name', 'sku', 'description',
                'image_path', 'temperature_options',
            ],
            'product.price.update' => ['prices'],
            'product.status.update' => [
                'offline_status', 'grabfood_status', 'is_active',
            ],
        ];

        $permissionChecks = [];
        foreach ($fieldPermissions as $permission => $fields) {
            if ($request->hasAny($fields)) {
                $permissionChecks[] = $permission;
            }
        }

        if ($permissionChecks === []) {
            return response()->json([
                'message' => 'Tidak ada field produk yang dapat diperbarui.',
            ], 422);
        }

        foreach ($permissionChecks as $permission) {
            if (!$request->user()->hasPermission($permission)) {
                return response()->json([
                    'message' => 'Kamu tidak memiliki izin untuk melakukan perubahan ini.',
                    'required_permission' => $permission,
                ], 403);
            }
        }

        $product = Product::query()->with('prices')->findOrFail($id);

        $validated = $request->validate([
            'category_id' => ['sometimes', 'required', 'integer', 'exists:categories,id'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'sku' => [
                'sometimes', 'nullable', 'string', 'max:50',
                Rule::unique('products', 'sku')->ignore($product->id),
            ],
            'description' => ['sometimes', 'nullable', 'string'],
            'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'temperature_options' => ['sometimes', 'nullable', 'array'],
            'temperature_options.*' => ['string', 'distinct', Rule::in(['HOT', 'ICED'])],
            'offline_status' => ['sometimes', 'required', Rule::in(['AVAILABLE', 'UNAVAILABLE'])],
            'grabfood_status' => ['sometimes', 'required', Rule::in(['AVAILABLE', 'UNAVAILABLE'])],
            'prices' => ['sometimes', 'required', 'array', 'min:1', 'max:2'],
            'prices.*.sales_channel' => ['required', Rule::in(['OFFLINE', 'GRABFOOD']), 'distinct'],
            'prices.*.price' => ['required', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $submittedPrices = collect($validated['prices'] ?? []);
        $offlineStatus = $validated['offline_status'] ?? $product->offline_status;
        $grabfoodStatus = $validated['grabfood_status'] ?? $product->grabfood_status;

        $priceErrors = $this->validateAvailableChannelPrices(
            $offlineStatus,
            $grabfoodStatus,
            $submittedPrices,
            $product
        );

        if ($priceErrors !== []) {
            throw \Illuminate\Validation\ValidationException::withMessages($priceErrors);
        }

        $updatedProduct = DB::transaction(function () use (
            $product,
            $validated,
            $submittedPrices,
            $offlineStatus,
            $grabfoodStatus,
            $request
        ) {
            $lockedProduct = Product::query()
                ->with('prices')
                ->lockForUpdate()
                ->findOrFail($product->id);

            $before = $lockedProduct->load('prices')->toArray();
            $productData = collect($validated)->except('prices')->all();

            if (isset($productData['name'])) {
                $productData['slug'] = $this->generateProductSlug(
                    $productData['name'],
                    $lockedProduct->id
                );
            }

            $lockedProduct->update($productData);

            foreach (['OFFLINE' => $offlineStatus, 'GRABFOOD' => $grabfoodStatus] as $channel => $status) {
                if (array_key_exists(
                    $channel === 'OFFLINE' ? 'offline_status' : 'grabfood_status',
                    $validated
                )) {
                    ProductPrice::where('product_id', $lockedProduct->id)
                        ->where('sales_channel', $channel)
                        ->update(['is_active' => $status === 'AVAILABLE']);
                }
            }

            foreach ($submittedPrices as $price) {
                $channel = $price['sales_channel'];
                $status = $channel === 'OFFLINE' ? $offlineStatus : $grabfoodStatus;

                ProductPrice::updateOrCreate(
                    [
                        'product_id' => $lockedProduct->id,
                        'sales_channel' => $channel,
                    ],
                    [
                        'price' => $price['price'],
                        'is_active' => $status === 'AVAILABLE',
                    ]
                );
            }

            $after = $lockedProduct->fresh()->load('prices')->toArray();
            $this->writeAuditLog($request, 'UPDATE_PRODUCT', $lockedProduct, [
                'before' => $before,
                'after' => $after,
            ]);

            return $lockedProduct->fresh()->load(['category', 'prices']);
        });

        return response()->json([
            'message' => 'Produk berhasil diperbarui.',
            'data' => $updatedProduct,
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $product = Product::query()->findOrFail($id);

        DB::transaction(function () use ($product, $request) {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $lockedProduct->update(['is_active' => false]);

            ProductPrice::where('product_id', $lockedProduct->id)
                ->update(['is_active' => false]);

            $this->writeAuditLog($request, 'DELETE_PRODUCT', $lockedProduct, [
                'name' => $lockedProduct->name,
                'sku' => $lockedProduct->sku,
            ]);

            $lockedProduct->delete();
        });

        return response()->json([
            'message' => 'Produk berhasil dinonaktifkan dan diarsipkan.',
        ]);
    }

    private function validateAvailableChannelPrices(
        string $offlineStatus,
        string $grabfoodStatus,
        $submittedPrices,
        ?Product $product = null
    ): array {
        $errors = [];
        $channels = [
            'OFFLINE' => $offlineStatus,
            'GRABFOOD' => $grabfoodStatus,
        ];

        foreach ($channels as $channel => $status) {
            if ($status !== 'AVAILABLE') {
                continue;
            }

            $hasSubmittedPrice = $submittedPrices->contains('sales_channel', $channel);
            if ($hasSubmittedPrice) {
                continue;
            }

            $hasExistingActivePrice = $product
                ? $product->prices()
                    ->where('sales_channel', $channel)
                    ->where('is_active', true)
                    ->exists()
                : false;

            if (!$hasExistingActivePrice) {
                $errors["prices.{$channel}"] = [
                    "Harga {$channel} wajib diisi jika status channel AVAILABLE.",
                ];
            }
        }

        return $errors;
    }

    private function generateProductSlug(string $name, ?int $ignoreId = null): string
    {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;
        $counter = 1;

        while (
            Product::withTrashed()
                ->where('slug', $slug)
                ->when($ignoreId, fn ($query) => $query->where('id', '!=', $ignoreId))
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter++;
        }

        return $slug;
    }

    private function writeAuditLog(
        Request $request,
        string $action,
        Product $product,
        array $metadata = []
    ): void {
        AuditLog::create([
            'user_id' => $request->user()->id,
            'action' => $action,
            'entity_type' => 'PRODUCT',
            'entity_id' => $product->id,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }
}
