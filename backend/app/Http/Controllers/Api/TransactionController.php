<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Promotion;
use App\Models\PromotionRedemption;
use App\Models\Transaction;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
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
        $actor = User::query()
            ->with('role')
            ->findOrFail((int) $request->user()->id);
        $isOwner = $actor->role?->slug === 'owner';

        $promotionCode = $request->input('promotion_code');
        if (is_string($promotionCode)) {
            $normalizedPromotionCode = mb_strtoupper(trim($promotionCode));
            $request->merge([
                'promotion_code' => $normalizedPromotionCode !== ''
                    ? $normalizedPromotionCode
                    : null,
            ]);
        }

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
            'promotion_code' => [
                'nullable',
                'string',
                'min:3',
                'max:32',
                function ($attribute, $value, $fail) {
                    if (
                        $value !== null
                        && !preg_match('/^[A-Z0-9_-]+$/D', trim(mb_strtoupper($value)))
                    ) {
                        $fail('Kode promosi hanya boleh berisi huruf kapital, angka, underscore, dan tanda hubung.');
                    }
                },
            ],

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

        if (isset($validated['promotion_code'])) {
            $validated['promotion_code'] = mb_strtoupper(
                trim($validated['promotion_code'])
            );
        }

        /*
         * Seluruh proses transaksi berada di dalam database
         * transaction agar data tidak tersimpan setengah jalan.
         */
        $actorId = (int) $request->user()->id;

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

            if (
                !empty($validated['promotion_code'])
                && !$actor->hasPermission('promotion.view')
            ) {
                abort(403, 'Kamu tidak memiliki izin untuk menggunakan kode promosi.');
            }

            $subtotal = 0;
            $preparedItems = [];

            foreach ($validated['items'] as $index => $item) {
                $temperature = $item['temperature'] ?? null;

                /*
                 * ITEM KATALOG
                 */
                if ($item['item_type'] === 'CATALOG') {
                    /*
                     * Kunci baris produk selama transaksi.
                     * Ini membantu mencegah perubahan status produk
                     * bersamaan dengan proses penjualan.
                     */
                    $product = Product::query()
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->find($item['product_id']);

                    if (!$product) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Produk tidak ditemukan atau sedang tidak aktif.',
                            ],
                        ]);
                    }

                    /*
                     * VALIDASI STATUS CHANNEL
                     */
                    $channelStatus = $validated['sales_channel']
                        === 'OFFLINE'
                            ? $product->offline_status
                            : $product->grabfood_status;

                    if ($channelStatus !== 'AVAILABLE') {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Produk tidak tersedia untuk channel penjualan ini.',
                            ],
                        ]);
                    }

                    /*
                     * VALIDASI PILIHAN SUHU
                     */
                    $allowedTemperatures =
                        $product->temperature_options ?? [];

                    if (!is_array($allowedTemperatures)) {
                        $allowedTemperatures = [];
                    }

                    if (count($allowedTemperatures) > 0) {
                        if ($temperature === null) {
                            throw ValidationException::withMessages([
                                "items.{$index}.temperature" => [
                                    "Silakan pilih suhu untuk produk {$product->name}.",
                                ],
                            ]);
                        }

                        if (
                            !in_array(
                                $temperature,
                                $allowedTemperatures,
                                true
                            )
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

                    /*
                     * AMBIL HARGA SESUAI CHANNEL
                     */
                    $price = ProductPrice::query()
                        ->where('product_id', $product->id)
                        ->where(
                            'sales_channel',
                            $validated['sales_channel']
                        )
                        ->where('is_active', true)
                        ->lockForUpdate()
                        ->first();

                    if (!$price) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Harga produk tidak tersedia untuk channel penjualan ini.',
                            ],
                        ]);
                    }

                    $unitPrice = (int) $price->price;

                    /*
                     * Validasi harga katalog dari database.
                     */
                    if (
                        $unitPrice < 1 ||
                        $unitPrice > 1000000000
                    ) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Harga produk berada di luar batas yang diizinkan.',
                            ],
                        ]);
                    }

                    $productId = $product->id;
                    $productName = $product->name;
                }

                /*
                 * ITEM MANUAL
                 */
                else {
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

                /*
                 * HITUNG SUBTOTAL ITEM
                 */
                $quantity = (int) $item['quantity'];

                /*
                 * Periksa overflow sebelum perkalian.
                 */
                if (
                    $unitPrice > intdiv(PHP_INT_MAX, $quantity)
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'Subtotal item terlalu besar untuk diproses.',
                        ],
                    ]);
                }

                $lineSubtotal = $unitPrice * $quantity;

                /*
                 * Periksa overflow sebelum penjumlahan.
                 */
                if (
                    $lineSubtotal > PHP_INT_MAX - $subtotal
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'Total transaksi terlalu besar.',
                        ],
                    ]);
                }

                $subtotal += $lineSubtotal;

                /*
                 * SIAPKAN DATA ITEM
                 */
                $preparedItems[] = [
                    'product_id' => $productId,
                    'item_type' => $item['item_type'],
                    'temperature' => $temperature,
                    'product_name_snapshot' => $productName,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $promotion = null;
            $promotionCodeSnapshot = null;
            $discount = 0;
            $total = $subtotal;

            if (!empty($validated['promotion_code'])) {
                $promotion = Promotion::query()
                    ->where('code', $validated['promotion_code'])
                    ->lockForUpdate()
                    ->first();

                $now = now();

                if (
                    !$promotion
                    || !$promotion->is_active
                    || $now->lt($promotion->starts_at)
                    || ($promotion->ends_at && $now->gt($promotion->ends_at))
                ) {
                    throw ValidationException::withMessages([
                        'promotion_code' => [
                            'Kode promosi tidak valid atau sedang tidak berlaku.',
                        ],
                    ]);
                }

                if ($subtotal < (int) $promotion->min_order_amount) {
                    throw ValidationException::withMessages([
                        'promotion_code' => [
                            'Subtotal belum memenuhi minimum pembelian promosi ini.',
                        ],
                    ]);
                }

                if (
                    $promotion->usage_limit !== null
                    && PromotionRedemption::query()
                        ->where('promotion_id', $promotion->id)
                        ->where(function ($query) use ($now) {
                            $query
                                ->where('status', 'REDEEMED')
                                ->orWhere(function ($reservedQuery) use ($now) {
                                    $reservedQuery
                                        ->where('status', 'RESERVED')
                                        ->where('reserved_until', '>', $now);
                                });
                        })
                        ->count() >= (int) $promotion->usage_limit
                ) {
                    throw ValidationException::withMessages([
                        'promotion_code' => [
                            'Kuota penggunaan promosi sudah habis.',
                        ],
                    ]);
                }

                if ($promotion->discount_type === 'PERCENTAGE') {
                    $percentage = (int) $promotion->discount_value;

                    // Integer arithmetic avoids overflowing subtotal * percentage.
                    $discount = intdiv($subtotal, 100) * $percentage
                        + intdiv(($subtotal % 100) * $percentage, 100);

                    if ($promotion->max_discount !== null) {
                        $discount = min(
                            $discount,
                            (int) $promotion->max_discount
                        );
                    }
                } else {
                    $discount = min(
                        $subtotal,
                        (int) $promotion->discount_value
                    );
                }

                // Payment requires a positive payable total; a promo cannot
                // reduce the transaction to zero.
                if ($discount <= 0 || $discount >= $subtotal) {
                    throw ValidationException::withMessages([
                        'promotion_code' => [
                            'Nilai diskon harus lebih kecil dari subtotal transaksi.',
                        ],
                    ]);
                }

                $total = $subtotal - $discount;
                $promotionCodeSnapshot = $promotion->code;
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
                'promotion_id' => $promotion?->id,
                'promotion_code_snapshot' => $promotionCodeSnapshot,
                'discount' => $discount,
                'total' => $total,

                'notes' => $validated['notes'] ?? null,
            ]);

            /*
             * SIMPAN SEMUA ITEM
             */
            $transaction->items()->createMany($preparedItems);

            if ($promotion) {
                PromotionRedemption::create([
                    'promotion_id' => $promotion->id,
                    'transaction_id' => $transaction->id,
                    'user_id' => $actor->id,
                    'code_snapshot' => $promotionCodeSnapshot,
                    'discount_amount' => $discount,
                    'status' => 'RESERVED',
                    'reserved_until' => now()->addMinutes(15),
                    'redeemed_at' => null,
                ]);
            }

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'CREATE_TRANSACTION',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'sales_channel' => $transaction->sales_channel,
                    'total' => $transaction->total,
                    'promotion_id' => $transaction->promotion_id,
                    'promotion_code' => $transaction->promotion_code_snapshot,
                    'discount' => $transaction->discount,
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
}