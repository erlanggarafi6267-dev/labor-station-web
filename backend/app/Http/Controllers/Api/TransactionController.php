<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{

    /**
     * Menampilkan daftar transaksi.
     */
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'sales_channel' => ['sometimes', 'required', 'in:OFFLINE,GRABFOOD'],
            'order_status' => [
                'sometimes',
                'required',
                'in:NEW,PREPARING,READY,COMPLETED,CANCELLED',
            ],
            'payment_status' => ['sometimes', 'required', 'in:UNPAID,PAID'],
            'search' => ['sometimes', 'required', 'string', 'max:100'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ]);

        $transactions = Transaction::query()
            ->with([
                'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
                'items.product:id,name,sku,image_path',
                'payment:id,transaction_id,method,amount,reference_number,paid_at',
                'user:id,name',
            ])
            ->when(
                isset($filters['sales_channel']),
                fn ($query) => $query->where('sales_channel', $filters['sales_channel'])
            )
            ->when(
                isset($filters['order_status']),
                fn ($query) => $query->where('order_status', $filters['order_status'])
            )
            ->when(
                isset($filters['payment_status']),
                fn ($query) => $query->where('payment_status', $filters['payment_status'])
            )
            ->when(
                isset($filters['search']),
                function ($query) use ($filters) {
                    $search = $filters['search'];

                    $query->where(function ($subQuery) use ($search) {
                        $subQuery
                            ->whereLike('invoice_number', "%{$search}%")
                            ->orWhereLike('customer_name', "%{$search}%");
                    });
                }
            )
            ->latest()
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        $transactions->setCollection(
            $transactions->getCollection()->map(
                fn (Transaction $transaction) => $this->transactionPayload($transaction)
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
    public function show(string $id): JsonResponse
    {
        $transaction = Transaction::query()->with([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'items.product:id,name,sku,image_path',
            'payment:id,transaction_id,method,amount,reference_number,paid_at',
            'user:id,name',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail transaksi berhasil diambil.',
            'data' => $this->transactionPayload($transaction),
        ]);
    }

    /**
     * Membuat transaksi baru.
     */
    public function store(Request $request): JsonResponse
    {
        // Kompatibilitas dengan request lama.
        // Item dengan product_id otomatis dianggap CATALOG.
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
                'max:2000',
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
                'max:' . PHP_INT_MAX,
            ],

            'items.*.quantity' => [
                'required',
                'integer',
                'min:1',
                'max:2147483647',
            ],

            'items.*.temperature' => [
                'nullable',
                'in:HOT,ICED',
            ],
        ]);

        $hasManualItems = collect($validated['items'])
            ->contains(fn (array $item) => $item['item_type'] === 'MANUAL');

        if (
            $hasManualItems &&
            !$request->user()->hasPermission('transaction.manual_item.create')
        ) {
            return response()->json([
                'message' => 'Kamu tidak memiliki izin untuk membuat item transaksi manual.',
                'required_permission' => 'transaction.manual_item.create',
            ], 403);
        }

        Validator::make(
            ['idempotency_key' => $request->header('Idempotency-Key')],
            ['idempotency_key' => ['required', 'uuid']]
        )->validate();

        $idempotencyKey = strtolower((string) $request->header('Idempotency-Key'));
        $requestHash = hash(
            'sha256',
            json_encode(
                $this->canonicalizePayload($validated),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
            )
        );
        $userId = $request->user()->id;

        try {
            $transaction = DB::transaction(function () use (
                $validated,
                $request,
                $idempotencyKey,
                $requestHash,
                $userId
            ) {
                DB::table('checkout_idempotency_keys')->insert([
                    'user_id' => $userId,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $requestHash,
                    'transaction_id' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $subtotal = 0;
                $preparedItems = [];

                foreach ($validated['items'] as $index => $item) {
                    $temperature = $item['temperature'] ?? null;

                    /*
                     * ITEM KATALOG
                     */
                    if ($item['item_type'] === 'CATALOG') {
                        // Serialize checkout against product archival/status changes.
                        // Product management mutations lock this same row.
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

                        // The catalogue hides products from inactive categories and
                        // unavailable channels. Enforce the same rules at checkout;
                        // clients must not be able to bypass them with a crafted ID.
                        $category = Category::query()
                            ->lockForUpdate()
                            ->find($product->category_id);

                        if (!$category || !$category->is_active) {
                            throw ValidationException::withMessages([
                                "items.{$index}.product_id" => [
                                    'Produk berada pada kategori yang tidak aktif.',
                                ],
                            ]);
                        }

                        $availabilityColumn = $validated['sales_channel'] === 'OFFLINE'
                            ? 'offline_status'
                            : 'grabfood_status';

                        if ($product->{$availabilityColumn} !== 'AVAILABLE') {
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

                        $productId = $product->id;
                        $productName = $product->name;
                        $unitPrice = (int) $price->price;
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

                    // Guard multiplication before it can overflow PHP_INT_MAX
                    // (the signed BIGINT ceiling used by the transaction schema).
                    if ($unitPrice > intdiv(PHP_INT_MAX, $quantity)) {
                        throw ValidationException::withMessages([
                            "items.{$index}.unit_price" => [
                                'Nilai harga dan jumlah item terlalu besar.',
                            ],
                        ]);
                    }

                    $lineSubtotal = $unitPrice * $quantity;

                    if ($lineSubtotal > PHP_INT_MAX - $subtotal) {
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

                    'user_id' => $request->user()->id,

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
                    'user_id' => $userId,
                    'action' => 'CREATE_TRANSACTION',
                    'entity_type' => 'TRANSACTION',
                    'entity_id' => $transaction->id,
                    'metadata' => [
                        'invoice_number' => $transaction->invoice_number,
                        'sales_channel' => $transaction->sales_channel,
                        'item_count' => count($preparedItems),
                        'subtotal' => $subtotal,
                        'total' => $transaction->total,
                        'order_status' => 'NEW',
                        'payment_status' => 'UNPAID',
                    ],
                    'created_at' => now(),
                ]);

                DB::table('checkout_idempotency_keys')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->update([
                        'transaction_id' => $transaction->id,
                        'updated_at' => now(),
                    ]);

            return $transaction;
            }, 3);
        } catch (QueryException $exception) {
            // A unique-key collision means another request may have completed
            // this checkout. Re-read only after the failed transaction rolled back.
            $record = DB::table('checkout_idempotency_keys')
                ->where('user_id', $userId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if (!$record) {
                throw $exception;
            }

            if (!hash_equals((string) $record->request_hash, $requestHash)) {
                return response()->json([
                    'message' => 'Idempotency key sudah digunakan untuk payload checkout yang berbeda.',
                    'code' => 'IDEMPOTENCY_KEY_PAYLOAD_MISMATCH',
                ], 409);
            }

            if (!$record->transaction_id) {
                return response()->json([
                    'message' => 'Checkout dengan key ini belum memiliki hasil yang dapat diputar ulang.',
                    'code' => 'IDEMPOTENCY_RESULT_UNAVAILABLE',
                ], 409);
            }

            $transaction = Transaction::query()->with([
                'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
                'items.product:id,name,sku,image_path',
                'payment:id,transaction_id,method,amount,reference_number,paid_at',
                'user:id,name',
            ])->findOrFail($record->transaction_id);

            return response()->json([
                'message' => 'Transaksi berhasil dibuat.',
                'data' => $this->transactionPayload($transaction),
            ], 201)->header('Idempotency-Replayed', 'true');
        }

        $transaction->load([
            'items:id,transaction_id,product_id,item_type,temperature,product_name_snapshot,unit_price,quantity,subtotal',
            'items.product:id,name,sku,image_path',
            'payment:id,transaction_id,method,amount,reference_number,paid_at',
            'user:id,name',
        ]);

        return response()->json([
            'message' => 'Transaksi berhasil dibuat.',
            'data' => $this->transactionPayload($transaction),
        ], 201)->header('Idempotency-Replayed', 'false');
    }

    /**
     * Serialize transaction data with an explicit allowlist.
     * Never return raw Eloquent models or unbounded nested relations.
     *
     * @return array<string, mixed>
     */
    private function transactionPayload(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'invoice_number' => $transaction->invoice_number,
            'customer_name' => $transaction->customer_name,
            'sales_channel' => $transaction->sales_channel,
            'order_status' => $transaction->order_status,
            'payment_status' => $transaction->payment_status,
            'subtotal' => $transaction->subtotal,
            'discount' => $transaction->discount,
            'total' => $transaction->total,
            'notes' => $transaction->notes,
            'completed_at' => $transaction->completed_at,
            'cancelled_at' => $transaction->cancelled_at,
            'platform_deduction' => $transaction->platform_deduction,
            'net_payout' => $transaction->net_payout,
            'payout_status' => $transaction->payout_status,
            'payout_date' => $transaction->payout_date,
            'created_at' => $transaction->created_at,
            'updated_at' => $transaction->updated_at,
            'items' => $transaction->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'item_type' => $item->item_type,
                'temperature' => $item->temperature,
                'product_name_snapshot' => $item->product_name_snapshot,
                'unit_price' => $item->unit_price,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
                'product' => $item->product ? [
                    'id' => $item->product->id,
                    'name' => $item->product->name,
                    'sku' => $item->product->sku,
                    'image_path' => $item->product->image_path,
                ] : null,
            ])->values(),
            'payment' => $transaction->payment ? [
                'id' => $transaction->payment->id,
                'method' => $transaction->payment->method,
                'amount' => $transaction->payment->amount,
                'reference_number' => $transaction->payment->reference_number,
                'paid_at' => $transaction->payment->paid_at,
            ] : null,
            'user' => $transaction->user ? [
                'id' => $transaction->user->id,
                'name' => $transaction->user->name,
            ] : null,
        ];
    }

    /**
     * Normalize associative keys before hashing so equivalent JSON key order
     * does not create a different idempotency fingerprint.
     *
     * @param array<mixed> $payload
     * @return array<mixed>
     */
    private function canonicalizePayload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->canonicalizePayload($value);
            }
        }

        if (!array_is_list($payload)) {
            ksort($payload);
        }

        return $payload;
    }
}