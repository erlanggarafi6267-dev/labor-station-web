<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\ProductRecipe;
use App\Models\Transaction;
use App\Models\User;
use App\Support\StockQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{
    /**
     * Payout values are internal accounting details and are only exposed to Owners.
     *
     * @var array<int, string>
     */
    private const OWNER_ONLY_PAYOUT_FIELDS = [
        'platform_deduction',
        'net_payout',
        'payout_status',
        'payout_date',
    ];

    /**
     * Menampilkan daftar transaksi.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeTransactionView($request);

        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);
        $isOwner = $actor->role?->slug === 'owner';

        $validated = $request->validate([
            'sales_channel' => [
                'nullable',
                'in:OFFLINE,GRABFOOD',
            ],
            'order_status' => [
                'nullable',
                'in:NEW,PREPARING,READY,COMPLETED,CANCELLED',
            ],
            'payment_status' => [
                'nullable',
                'in:UNPAID,PAID,REFUNDED',
            ],
            'search' => [
                'nullable',
                'string',
                'max:100',
            ],
            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],
        ]);

        $paymentRelation = $isOwner
            ? 'payment'
            : 'payment:id,transaction_id,method,amount,reference_number,paid_at';

        $transactions = Transaction::query()
            ->with(['items', $paymentRelation, 'refund'])
            ->when(
                !empty($validated['sales_channel']),
                fn ($query) => $query->where(
                    'sales_channel',
                    $validated['sales_channel']
                )
            )
            ->when(
                !empty($validated['order_status']),
                fn ($query) => $query->where(
                    'order_status',
                    $validated['order_status']
                )
            )
            ->when(
                !empty($validated['payment_status']),
                fn ($query) => $query->where(
                    'payment_status',
                    $validated['payment_status']
                )
            )
            ->when(
                !empty($validated['search']),
                function ($query) use ($validated) {
                    $search = $validated['search'];

                    $pattern = '%' . mb_strtolower($search) . '%';

                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(invoice_number) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(customer_name) LIKE ?', [$pattern]);
                    });
                }
            )
            ->latest()
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $transactions->getCollection()->each(
            fn (Transaction $transaction) => $this->applyFinancialVisibility(
                $transaction,
                $isOwner
            )
        );

        return response()->json([
            'message' => 'Daftar transaksi berhasil diambil.',
            'data' => $transactions,
        ]);
    }

    /**
     * Menampilkan detail transaksi.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $this->authorizeTransactionView($request);

        $relations = [
            'items.product',
            'refund.processor:id,name',
            'user:id,name',
        ];

        // Resolve the current database role; do not trust a cached auth relation
        // for deciding whether internal stock-usage data may leave the API.
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);

        // Pemakaian bahan bersifat internal dan hanya boleh terlihat oleh Owner.
        $isOwner = $actor->role?->slug === 'owner';

        $relations[] = $isOwner
            ? 'payment'
            : 'payment:id,transaction_id,method,amount,reference_number,paid_at';

        if ($isOwner) {
            $relations[] = 'stockUsage.recorder:id,name';
            $relations[] = 'stockUsage.items.ingredient:id,name,unit';
            $relations[] = 'stockUsage.items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at';
            $relations[] = 'inventoryConsumption.recorder:id,name';
            $relations[] = 'inventoryConsumption.usages.ingredient:id,name,unit';
            $relations[] = 'inventoryConsumption.usages.stockMovement:id,type,quantity,stock_before,stock_after,movement_at';
            $relations[] = 'inventoryRestoration.restorer:id,name';
            $relations[] = 'inventoryRestoration.items.usage';
            $relations[] = 'inventoryRestoration.items.stockMovement:id,type,quantity,stock_before,stock_after,movement_at';
        }

        $transaction = Transaction::with($relations)->findOrFail($id);

        $this->applyFinancialVisibility($transaction, $isOwner);

        return response()->json([
            'message' => 'Detail transaksi berhasil diambil.',
            'data' => $transaction,
        ]);
    }

    /**
     * Membuat transaksi baru.
     *
     * Semua harga katalog diambil dari database.
     * Harga item manual tetap dihitung oleh backend.
     */
    public function store(Request $request): JsonResponse
    {
        // Reject unauthorized callers before request normalization, validation,
        // or catalog existence checks can disclose application state.
        $actorId = (int) $request->user()->id;
        $preflightActor = User::query()
            ->with('role')
            ->findOrFail($actorId);

        if (!$preflightActor->hasPermission('transaction.create')) {
            abort(403, 'Kamu tidak memiliki izin untuk membuat transaksi.');
        }

        /*
         * Kompatibilitas dengan request lama.
         * Item dengan product_id dianggap CATALOG.
         * Item tanpa product_id dianggap MANUAL.
         */
        $items = $request->input('items', []);

        if (is_array($items)) {
            foreach ($items as $index => $item) {
                if (
                    is_array($item) &&
                    !isset($item['item_type'])
                ) {
                    $items[$index]['item_type'] =
                        !empty($item['product_id'])
                            ? 'CATALOG'
                            : 'MANUAL';
                }
            }

            $request->merge([
                'items' => $items,
            ]);
        }

        /*
         * Validasi request.
         *
         * Batas teknis:
         * Harga satuan maksimal Rp1.000.000.000.
         * Kuantitas maksimal 10.000 per item.
         * Maksimal 100 baris item per transaksi.
         */
        $validated = $request->validate([
            'customer_name' => [
                'nullable',
                'string',
                'max:100',
            ],

            'sales_channel' => [
                'required',
                'in:OFFLINE,GRABFOOD',
            ],

            'notes' => [
                'nullable',
                'string',
                'max:5000',
            ],

            'items' => [
                'required',
                'array',
                'min:1',
                'max:100',
            ],

            'items.*.item_type' => [
                'required',
                'in:CATALOG,MANUAL',
            ],

            'items.*.product_id' => [
                'nullable',
                'integer',
                'required_if:items.*.item_type,CATALOG',
                'exists:products,id',
            ],

            'items.*.name' => [
                'required_if:items.*.item_type,MANUAL',
                'nullable',
                'string',
                'max:150',
            ],

            'items.*.unit_price' => [
                'required_if:items.*.item_type,MANUAL',
                'nullable',
                'integer',
                'min:1',
                'max:1000000000',
            ],

            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
                'max:10000',
            ],

            'items.*.temperature' => [
                'nullable',
                'in:HOT,ICED',
            ],
        ]);

        /*
         * Seluruh proses transaksi berada di dalam database
         * transaction agar data tidak tersimpan setengah jalan.
         */
        $transaction = DB::transaction(function () use (
            $validated,
            $actorId
        ) {
            /*
             * Lock actor sebelum row produk untuk menyamakan urutan lock
             * dengan jalur RBAC lain dan mencegah permission stale.
             */
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            if (!$actor->hasPermission('transaction.create')) {
                abort(403, 'Kamu tidak memiliki izin untuk membuat transaksi.');
            }

            $subtotal = 0;
            $preparedItems = [];

            // Acquire all mutable rows in a deterministic order before building
            // line snapshots: products -> prices -> recipe ingredients.
            $catalogItems = array_values(array_filter(
                $validated['items'],
                static fn (array $item): bool => $item['item_type'] === 'CATALOG'
            ));
            $productIds = collect($catalogItems)
                ->pluck('product_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $products = empty($productIds)
                ? collect()
                : Product::query()
                    ->where('is_active', true)
                    ->whereIn('id', $productIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            $prices = empty($productIds)
                ? collect()
                : ProductPrice::query()
                    ->whereIn('product_id', $productIds)
                    ->where('sales_channel', $validated['sales_channel'])
                    ->where('is_active', true)
                    ->orderBy('product_id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('product_id');

            $variantKeysByProduct = [];
            foreach ($catalogItems as $item) {
                $productId = (int) $item['product_id'];
                $temperatureKey = !empty($item['temperature'])
                    ? strtoupper((string) $item['temperature'])
                    : 'ALL';
                $variantKeysByProduct[$productId][$temperatureKey] = true;
            }

            $recipesByProduct = empty($productIds)
                ? collect()
                : ProductRecipe::query()
                    ->whereIn('product_id', $productIds)
                    ->orderBy('product_id')
                    ->orderBy('temperature_key')
                    ->orderBy('ingredient_id')
                    ->get()
                    ->groupBy('product_id');

            $selectedRecipes = collect();
            foreach ($variantKeysByProduct as $productId => $variantKeys) {
                foreach ($recipesByProduct->get($productId, collect()) as $recipe) {
                    if (isset($variantKeys[$recipe->temperature_key])) {
                        $selectedRecipes->push($recipe);
                    }
                }
            }

            $recipeIngredientIds = $selectedRecipes
                ->pluck('ingredient_id')
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            $recipeIngredients = empty($recipeIngredientIds)
                ? collect()
                : Ingredient::query()
                    ->whereIn('id', $recipeIngredientIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($recipeIngredients->count() !== count($recipeIngredientIds)) {
                throw ValidationException::withMessages([
                    'items' => ['Satu atau lebih bahan dalam resep tidak ditemukan. Periksa konfigurasi resep produk.'],
                ]);
            }

            $recipeSnapshots = [];
            foreach ($selectedRecipes as $recipe) {
                $ingredient = $recipeIngredients->get($recipe->ingredient_id);
                $quantityPerUnitMilli = StockQuantity::parse((string) $recipe->quantity_per_unit);

                if (!$ingredient || !$ingredient->is_active) {
                    throw ValidationException::withMessages([
                        'items' => ['Bahan pada resep tidak aktif. Perbarui resep sebelum membuat transaksi.'],
                    ]);
                }

                if (
                    $recipe->unit_snapshot !== $ingredient->unit
                    || $quantityPerUnitMilli === null
                    || $quantityPerUnitMilli <= 0
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "Snapshot resep untuk bahan {$ingredient->name} tidak valid. Perbarui resep sebelum membuat transaksi.",
                        ],
                    ]);
                }

                $variantKey = $recipe->product_id . ':' . $recipe->temperature_key;
                $recipeSnapshots[$variantKey][] = [
                    'ingredient_id' => (int) $ingredient->id,
                    'ingredient_name_snapshot' => $ingredient->name,
                    'temperature_key' => $recipe->temperature_key,
                    'quantity_per_unit' => StockQuantity::format($quantityPerUnitMilli),
                    'unit_snapshot' => $recipe->unit_snapshot,
                ];
            }

            foreach ($validated['items'] as $index => $item) {
                $temperature = $item['temperature'] ?? null;
                $recipeSnapshot = [];

                /*
                 * ITEM KATALOG
                 */
                if ($item['item_type'] === 'CATALOG') {
                    $productId = (int) $item['product_id'];
                    $product = $products->get($productId);

                    if (!$product) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Produk tidak ditemukan atau sedang tidak aktif.',
                            ],
                        ]);
                    }

                    $channelStatus = $validated['sales_channel'] === 'OFFLINE'
                        ? $product->offline_status
                        : $product->grabfood_status;

                    if ($channelStatus !== 'AVAILABLE') {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Produk tidak tersedia untuk channel penjualan ini.',
                            ],
                        ]);
                    }

                    $allowedTemperatures = $product->temperature_options ?? [];
                    if (!is_array($allowedTemperatures)) {
                        $allowedTemperatures = [];
                    }

                    if (count($allowedTemperatures) > 0) {
                        if (
                            $temperature === null
                            || !in_array($temperature, $allowedTemperatures, true)
                        ) {
                            throw ValidationException::withMessages([
                                "items.{$index}.temperature" => [
                                    "Pilihan suhu tidak tersedia untuk produk {$product->name}.",
                                ],
                            ]);
                        }
                    } elseif ($temperature !== null) {
                        throw ValidationException::withMessages([
                            "items.{$index}.temperature" => [
                                "Produk {$product->name} tidak memiliki pilihan suhu.",
                            ],
                        ]);
                    }

                    $price = $prices->get($productId);
                    if (!$price) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Harga produk tidak tersedia untuk channel penjualan ini.',
                            ],
                        ]);
                    }

                    $unitPrice = (int) $price->price;
                    if ($unitPrice < 1 || $unitPrice > 1000000000) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Harga produk berada di luar batas yang diizinkan.',
                            ],
                        ]);
                    }

                    $productName = $product->name;
                    $temperatureKey = $temperature
                        ? strtoupper((string) $temperature)
                        : 'ALL';
                    $recipeSnapshot = $recipeSnapshots[$productId . ':' . $temperatureKey] ?? [];
                } else {
                    /*
                     * ITEM MANUAL
                     */
                    if ($temperature !== null) {
                        throw ValidationException::withMessages([
                            "items.{$index}.temperature" => [
                                'Item manual tidak memiliki pilihan suhu.',
                            ],
                        ]);
                    }

                    $productId = null;
                    $productName = $item['name'];
                    $unitPrice = (int) $item['unit_price'];
                }

                $quantity = (int) $item['quantity'];

                foreach ($recipeSnapshot as $snapshotLine) {
                    $perUnitMilli = StockQuantity::parse(
                        (string) $snapshotLine['quantity_per_unit']
                    );

                    if (
                        $perUnitMilli === null
                        || $perUnitMilli <= 0
                        || $perUnitMilli > intdiv(StockQuantity::MAX_MILLI, $quantity)
                    ) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Jumlah resep untuk kuantitas transaksi melebihi kapasitas inventaris.',
                            ],
                        ]);
                    }
                }

                if ($unitPrice > intdiv(PHP_INT_MAX, $quantity)) {
                    throw ValidationException::withMessages([
                        'items' => ['Subtotal item terlalu besar untuk diproses.'],
                    ]);
                }

                $lineSubtotal = $unitPrice * $quantity;

                if ($lineSubtotal > PHP_INT_MAX - $subtotal) {
                    throw ValidationException::withMessages([
                        'items' => ['Total transaksi terlalu besar.'],
                    ]);
                }

                $subtotal += $lineSubtotal;

                $preparedItems[] = [
                    'product_id' => $productId,
                    'item_type' => $item['item_type'],
                    'temperature' => $temperature,
                    'product_name_snapshot' => $productName,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $lineSubtotal,
                    'recipe_snapshot' => $recipeSnapshot,
                ];
            }

            /*
             * BUAT TRANSAKSI
             */
            $transaction = Transaction::create([
                'invoice_number' => 'LS-' .
                    now()->format('YmdHis') . '-' .
                    Str::upper(Str::random(6)),

                'payout_status' =>
                    $validated['sales_channel'] === 'GRABFOOD'
                        ? 'PENDING'
                        : null,

                'platform_deduction' => null,
                'net_payout' => null,
                'payout_date' => null,

                /*
                 * Identitas kasir diambil dari autentikasi.
                 * Tidak menerima user_id dari request.
                 */
                'user_id' => $actor->id,

                'customer_name' =>
                    $validated['customer_name'] ?? null,

                'sales_channel' => $validated['sales_channel'],

                'order_status' => 'NEW',
                'payment_status' => 'UNPAID',

                'subtotal' => $subtotal,
                'discount' => 0,
                'total' => $subtotal,

                'notes' => $validated['notes'] ?? null,
            ]);

            /*
             * SIMPAN SEMUA ITEM
             */
            $transaction->items()->createMany($preparedItems);

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CREATE_TRANSACTION',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'sales_channel' => $transaction->sales_channel,
                    'total' => $transaction->total,
                    'item_count' => count($preparedItems),
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        $transaction->load([
            'items.product',
            'payment',
        ]);

        $actor = User::query()->with('role')->findOrFail($actorId);
        $this->applyFinancialVisibility(
            $transaction,
            $actor->role?->slug === 'owner'
        );

        return response()->json([
            'message' => 'Transaksi berhasil dibuat.',
            'data' => $transaction,
        ], 201);
    }

    /**
     * Keep internal GrabFood payout accounting fields Owner-only on every
     * transaction response path, including create responses.
     */
    /**
     * Apply response-level financial property authorization.
     * Payment model attributes are private by default and only revealed to Owners.
     */
    private function applyFinancialVisibility(
        Transaction $transaction,
        bool $isOwner
    ): void {
        $payment = $transaction->getRelation('payment');

        if ($isOwner) {
            $payment?->makeVisible([
                'cash_received',
                'change_amount',
                'verified_by',
            ]);

            return;
        }

        $transaction->makeHidden(self::OWNER_ONLY_PAYOUT_FIELDS);

        $payment?->makeHidden([
            'cash_received',
            'change_amount',
            'verified_by',
        ]);
    }

    /**
     * Enforce transaction read permission against the persisted actor even
     * when route middleware is bypassed or misconfigured.
     */
    private function authorizeTransactionView(Request $request): void
    {
        $actor = User::query()->with('role')->findOrFail(
            (int) $request->user()->id
        );

        if (!$actor->hasPermission('transaction.view')) {
            abort(403, 'Kamu tidak memiliki izin untuk melihat transaksi.');
        }
    }
}
