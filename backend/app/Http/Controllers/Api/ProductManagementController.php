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
    /**
     * Daftar produk untuk pengelolaan produk.
     */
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
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $query->where(function ($subQuery) use ($search) {
                        $subQuery
                            ->whereLike('name', "%{$search}%")
                            ->orWhereLike('sku', "%{$search}%");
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
            ->when(
                ($validated['status'] ?? 'active') !== 'all',
                function ($query) use ($validated) {
                    $query->where(
                        'is_active',
                        ($validated['status'] ?? 'active') === 'active'
                    );
                }
            )
            ->orderBy('name')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $products->setCollection(
            $products->getCollection()->map(
                fn (Product $product) => $this->productPayload($product)
            )
        );

        return response()->json([
            'message' => 'Daftar produk berhasil diambil.',
            'data' => $products,
        ]);
    }

    /**
     * Detail satu produk.
     */
    public function show(int $id): JsonResponse
    {
        $product = Product::with([
            'category',
            'prices',
            'priceHistories.changedBy:id,name',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail produk berhasil diambil.',
            'data' => $this->productPayload($product),
        ]);
    }

    /**
     * Membuat produk dengan satu atau dua harga channel.
     *
     * Produk OFFLINE saja cukup mengirim satu harga OFFLINE.
     * Produk yang tersedia di kedua channel mengirim dua harga.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => [
                'required',
                'integer',
                'exists:categories,id',
            ],
            'name' => ['required', 'string', 'max:150'],
            'sku' => [
                'nullable',
                'string',
                'max:50',
                'unique:products,sku',
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'image_path' => ['nullable', 'string', 'max:255'],

            'temperature_options' => ['nullable', 'array'],
            'temperature_options.*' => [
                'string',
                'distinct',
                Rule::in(['HOT', 'ICED']),
            ],

            'offline_status' => [
                'required',
                Rule::in(['AVAILABLE', 'UNAVAILABLE']),
            ],
            'grabfood_status' => [
                'required',
                Rule::in(['AVAILABLE', 'UNAVAILABLE']),
            ],

            'prices' => ['required', 'array', 'min:1', 'max:2'],
            'prices.*.sales_channel' => [
                'required',
                Rule::in(['OFFLINE', 'GRABFOOD']),
                'distinct',
            ],
            'prices.*.price' => [
                'required',
                'integer',
                'min:1',
                'max:' . PHP_INT_MAX,
            ],
        ]);

        $prices = collect($validated['prices']);

        $priceChannels = $prices
            ->pluck('sales_channel')
            ->unique()
            ->values();

        if ($priceChannels->count() !== $prices->count()) {
            return response()->json([
                'message' => 'Setiap channel hanya boleh memiliki satu harga.',
            ], 422);
        }

        $priceErrors = $this->validateAvailableChannelPrices(
            $validated['offline_status'],
            $validated['grabfood_status'],
            $prices
        );

        if (!empty($priceErrors)) {
            return response()->json([
                'message' => 'Harga untuk channel yang tersedia wajib diisi.',
                'errors' => $priceErrors,
            ], 422);
        }

        $product = DB::transaction(function () use (
            $validated,
            $prices,
            $request
        ) {
            $category = Category::query()
                ->lockForUpdate()
                ->findOrFail($validated['category_id']);

            if (!$category->is_active) {
                abort(422, 'Kategori yang dipilih tidak aktif.');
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

                $this->recordPriceHistory(
                    $request,
                    $product,
                    $channel,
                    null,
                    (int) $price['price'],
                    'INITIAL'
                );
            }

            $this->writeAuditLog(
                $request,
                'CREATE_PRODUCT',
                $product,
                [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'prices' => $prices->values()->all(),
                    'offline_status' => $product->offline_status,
                    'grabfood_status' => $product->grabfood_status,
                ]
            );

            return $product->load([
                'category',
                'prices',
            ]);
        });

        return response()->json([
            'message' => 'Produk berhasil ditambahkan.',
            'data' => $this->productPayload($product),
        ], 201);
    }

    /**
     * Memperbarui data produk dan harga.
     *
     * Harga dapat diperbarui per channel tanpa harus mengirim
     * harga channel lainnya.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        // ==================================================
        // PERMISSION CHECK
        // ==================================================

        $permissionChecks = [];

        // Perubahan informasi utama produk.
        if ($request->hasAny([
            'category_id',
            'name',
            'sku',
            'description',
            'image_path',
            'temperature_options',
        ])) {
            $permissionChecks[] = 'product.update';
        }

        // Perubahan harga OFFLINE / GRABFOOD.
        if ($request->has('prices')) {
            $permissionChecks[] = 'product.price.update';
        }

        // Perubahan status ketersediaan produk.
        if ($request->hasAny([
            'offline_status',
            'grabfood_status',
            'is_active',
        ])) {
            $permissionChecks[] = 'product.status.update';
        }

        // Tolak request kosong atau field yang tidak termasuk kontrak update.
        if ($permissionChecks === []) {
            return response()->json([
                'message' => 'Tidak ada field produk yang dapat diperbarui.',
            ], 422);
        }

        // Pastikan seluruh permission terpenuhi.
        foreach (array_unique($permissionChecks) as $permission) {
            if (!$request->user()->hasPermission($permission)) {
                return response()->json([
                    'message' => 'Kamu tidak memiliki izin untuk melakukan perubahan ini.',
                    'required_permission' => $permission,
                ], 403);
            }
        }

        // Lock and validate against the same database snapshot used for writes.
        // Authorization above intentionally runs before resolving the target ID.
        $updatedProduct = DB::transaction(function () use ($request, $id) {
            $product = Product::query()
                ->with('prices')
                ->lockForUpdate()
                ->findOrFail($id);

            $validated = $request->validate([
                'category_id' => [
                    'sometimes',
                    'required',
                    'integer',
                    'exists:categories,id',
                ],
                'name' => ['sometimes', 'required', 'string', 'max:150'],
                'sku' => [
                    'sometimes',
                    'nullable',
                    'string',
                    'max:50',
                    Rule::unique('products', 'sku')->ignore($product->id),
                ],
                'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
                'image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
                'temperature_options' => ['sometimes', 'nullable', 'array'],
                'temperature_options.*' => [
                    'string',
                    'distinct',
                    Rule::in(['HOT', 'ICED']),
                ],
                'offline_status' => [
                    'sometimes',
                    'required',
                    Rule::in(['AVAILABLE', 'UNAVAILABLE']),
                ],
                'grabfood_status' => [
                    'sometimes',
                    'required',
                    Rule::in(['AVAILABLE', 'UNAVAILABLE']),
                ],
                'prices' => ['sometimes', 'required', 'array', 'min:1', 'max:2'],
                'prices.*.sales_channel' => [
                    'required',
                    Rule::in(['OFFLINE', 'GRABFOOD']),
                    'distinct',
                ],
                'prices.*.price' => ['required', 'integer', 'min:1', 'max:' . PHP_INT_MAX],
                'is_active' => ['sometimes', 'boolean'],
            ]);

            if (isset($validated['category_id'])) {
                $category = Category::query()
                    ->lockForUpdate()
                    ->findOrFail($validated['category_id']);

                if (!$category->is_active) {
                    abort(422, 'Kategori yang dipilih tidak aktif.');
                }
            }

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
                return response()->json([
                    'message' => 'Channel yang tersedia wajib memiliki harga.',
                    'errors' => $priceErrors,
                ], 422);
            }

            $before = $product->fresh()
                ->load('prices')
                ->toArray();

            $productData = collect($validated)->except('prices')->all();
            if (isset($productData['name'])) {
                $productData['slug'] = $this->generateProductSlug(
                    $productData['name'],
                    $product->id
                );
            }

            $product->update($productData);

            if (isset($validated['offline_status'])) {
                ProductPrice::where('product_id', $product->id)
                    ->where('sales_channel', 'OFFLINE')
                    ->update(['is_active' => $offlineStatus === 'AVAILABLE']);
            }

            if (isset($validated['grabfood_status'])) {
                ProductPrice::where('product_id', $product->id)
                    ->where('sales_channel', 'GRABFOOD')
                    ->update(['is_active' => $grabfoodStatus === 'AVAILABLE']);
            }

            foreach ($submittedPrices as $price) {
                $channel = $price['sales_channel'];
                $status = $channel === 'OFFLINE' ? $offlineStatus : $grabfoodStatus;

                $existingPrice = ProductPrice::query()
                    ->where('product_id', $product->id)
                    ->where('sales_channel', $channel)
                    ->lockForUpdate()
                    ->first();

                $oldPrice = $existingPrice?->price === null
                    ? null
                    : (int) $existingPrice->price;
                $newPrice = (int) $price['price'];

                ProductPrice::updateOrCreate(
                    [
                        'product_id' => $product->id,
                        'sales_channel' => $channel,
                    ],
                    [
                        'price' => $newPrice,
                        'is_active' => $status === 'AVAILABLE',
                    ]
                );

                if ($oldPrice !== $newPrice) {
                    $this->recordPriceHistory(
                        $request,
                        $product,
                        $channel,
                        $oldPrice,
                        $newPrice,
                        $oldPrice === null ? 'INITIAL' : 'UPDATE'
                    );
                }
            }

            $this->writeAuditLog(
                $request,
                'UPDATE_PRODUCT',
                $product,
                [
                    'before' => $before,
                    'after' => $product->fresh()->load('prices')->toArray(),
                ]
            );

            return $product->fresh()->load(['category', 'prices']);
        });

        if ($updatedProduct instanceof JsonResponse) {
            return $updatedProduct;
        }

        return response()->json([
            'message' => 'Produk berhasil diperbarui.',
            'data' => $this->productPayload($updatedProduct),
        ]);
    }

    /**
     * Menghapus produk secara soft delete.
     * Data transaksi lama tetap dipertahankan.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        DB::transaction(function () use ($id, $request) {
            $product = Product::query()
                ->lockForUpdate()
                ->findOrFail($id);

            $product->update([
                'is_active' => false,
            ]);

            ProductPrice::where('product_id', $product->id)
                ->update([
                    'is_active' => false,
                ]);

            $product->delete();

            $this->writeAuditLog(
                $request,
                'DELETE_PRODUCT',
                $product,
                [
                    'name' => $product->name,
                    'sku' => $product->sku,
                ]
            );
        });

        return response()->json([
            'message' => 'Produk berhasil dinonaktifkan dan diarsipkan.',
        ]);
    }

    /**
     * Stable public representation; internal model attributes never cross the API boundary.
     * @return array<string, mixed>
     */
    private function productPayload(Product $product): array
    {
        $payload = [
            'id' => $product->id,
            'category_id' => $product->category_id,
            'name' => $product->name,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'description' => $product->description,
            'image_path' => $product->image_path,
            'temperature_options' => $product->temperature_options,
            'offline_status' => $product->offline_status,
            'grabfood_status' => $product->grabfood_status,
            'is_active' => $product->is_active,
            'created_at' => $product->created_at?->toISOString(),
            'updated_at' => $product->updated_at?->toISOString(),
        ];

        if ($product->relationLoaded('category')) {
            $category = $product->category;
            $payload['category'] = $category ? [
                'id' => $category->id,
                'name' => $category->name,
                'slug' => $category->slug,
            ] : null;
        }

        if ($product->relationLoaded('prices')) {
            $payload['prices'] = $product->prices->map(fn ($price) => [
                'id' => $price->id,
                'sales_channel' => $price->sales_channel,
                'price' => $price->price,
                'is_active' => $price->is_active,
            ])->values();
        }

        if ($product->relationLoaded('priceHistories')) {
            $payload['price_histories'] = $product->priceHistories->map(fn ($history) => [
                'id' => $history->id,
                'sales_channel' => $history->sales_channel,
                'old_price' => $history->old_price,
                'new_price' => $history->new_price,
                'change_type' => $history->change_type,
                'actor_name' => $history->actor_name,
                'created_at' => $history->created_at?->toISOString(),
            ])->values();
        }

        return $payload;
    }

    /**
     * Memastikan channel AVAILABLE memiliki harga.
     *
     * Untuk update, harga aktif lama tetap dapat digunakan
     * jika harga channel tersebut tidak dikirim ulang.
     */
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

            $hasSubmittedPrice = $submittedPrices->contains(
                'sales_channel',
                $channel
            );

            if ($hasSubmittedPrice) {
                continue;
            }

            // A channel's availability flag controls whether its stored price
            // is selectable; it must not erase the configured price. Allow
            // re-enabling a channel using that retained price.
            $hasExistingPrice = $product
                ? $product->prices()
                    ->where('sales_channel', $channel)
                    ->exists()
                : false;

            if (!$hasExistingPrice) {
                $errors["prices.{$channel}"] = [
                    "Harga {$channel} wajib diisi jika status channel AVAILABLE.",
                ];
            }
        }

        return $errors;
    }

    /**
     * Membuat slug unik untuk produk.
     */
    private function generateProductSlug(
        string $name,
        ?int $ignoreId = null
    ): string {
        $baseSlug = Str::slug($name);
        $slug = $baseSlug;
        $counter = 1;

        while (
            Product::withTrashed()
                ->where('slug', $slug)
                ->when(
                    $ignoreId,
                    fn ($query) => $query->where('id', '!=', $ignoreId)
                )
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Records price changes in the same transaction as the product update.
     * History is append-only and intentionally has no update/delete endpoint.
     */
    private function recordPriceHistory(
        Request $request,
        Product $product,
        string $channel,
        ?int $oldPrice,
        int $newPrice,
        string $changeType
    ): void {
        DB::table('product_price_histories')->insert([
            'product_id' => $product->id,
            'changed_by' => $request->user()->id,
            'actor_user_id' => $request->user()->id,
            'actor_name' => $request->user()->name,
            'sales_channel' => $channel,
            'old_price' => $oldPrice,
            'new_price' => $newPrice,
            'change_type' => $changeType,
            'created_at' => now(),
        ]);
    }

    /**
     * Menulis aktivitas ke audit log.
     */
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