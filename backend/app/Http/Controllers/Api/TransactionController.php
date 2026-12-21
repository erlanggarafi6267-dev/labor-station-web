<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TransactionController extends Controller
{

    /**
 * Mengubah status pesanan.
 */
public function updateStatus(Request $request, string $id): JsonResponse
{
    $validated = $request->validate([
        'order_status' => [
            'required',
            'in:NEW,PROCESSING,READY,COMPLETED,CANCELLED',
        ],
    ]);

    $transaction = Transaction::findOrFail($id);

    $currentStatus = $transaction->order_status;
    $newStatus = $validated['order_status'];

    $allowedTransitions = [
        'NEW' => ['PROCESSING', 'CANCELLED'],
        'PROCESSING' => ['READY', 'CANCELLED'],
        'READY' => ['COMPLETED'],
        'COMPLETED' => [],
        'CANCELLED' => [],
    ];

    if (!in_array(
        $newStatus,
        $allowedTransitions[$currentStatus] ?? [],
        true
    )) {
        return response()->json([
            'message' => "Status tidak dapat diubah dari {$currentStatus} menjadi {$newStatus}.",
        ], 422);
    }

    if ($newStatus === 'CANCELLED' &&
        $transaction->payment_status === 'PAID') {
        return response()->json([
            'message' => 'Transaksi yang sudah lunas tidak dapat dibatalkan melalui fitur ini.',
        ], 422);
    }

    $transaction->update([
        'order_status' => $newStatus,
    ]);

    return response()->json([
        'message' => 'Status pesanan berhasil diperbarui.',
        'data' => $transaction->fresh(),
    ]);
}

    /**
     * Menampilkan daftar transaksi.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'sales_channel' => ['nullable', Rule::in(['OFFLINE', 'GRABFOOD'])],
            'order_status' => [
                'nullable',
                Rule::in(['NEW', 'PREPARING', 'READY', 'COMPLETED', 'CANCELLED']),
            ],
            'payment_status' => ['nullable', Rule::in(['UNPAID', 'PAID'])],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $transactions = Transaction::query()
            ->with([
                'items',
                'payment:id,transaction_id,method,reference_number,paid_at',
                'user:id,name',
            ])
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
                    $pattern = '%' . mb_strtolower($validated['search']) . '%';

                    $query->where(function ($subQuery) use ($pattern) {
                        $subQuery
                            ->whereRaw('LOWER(invoice_number) LIKE ?', [$pattern])
                            ->orWhereRaw('LOWER(customer_name) LIKE ?', [$pattern]);
                    });
                }
            )
            ->latest('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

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
        $transaction = Transaction::with([
            'items.product:id,name',
            'payment:id,transaction_id,method,reference_number,paid_at',
            'user:id,name',
        ])->findOrFail($id);

        return response()->json([
            'message' => 'Detail transaksi berhasil diambil.',
            'data' => $transaction,
        ]);
    }

    /**
     * Membuat transaksi baru.
     */
    public function store(Request $request): JsonResponse
    {
        // Enforce the request envelope before iterating caller-controlled items.
        // This prevents oversized arrays from being normalized before validation.
        $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
        ]);

        // Kompatibilitas dengan request lama.
        // Item dengan product_id otomatis dianggap CATALOG.
        $items = $request->input('items');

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
                'max:'.PHP_INT_MAX,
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

        $transaction = DB::transaction(function () use (
            $validated,
            $request
        ) {
            $subtotal = 0;
            $preparedItems = [];

            foreach ($validated['items'] as $index => $item) {
                $temperature = $item['temperature'] ?? null;

                /*
                 * ITEM KATALOG
                 */
                if ($item['item_type'] === 'CATALOG') {
                    // Serialize checkout against concurrent product deactivation
                    // or channel-availability edits.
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

                    // Re-check category activation on the server. The catalog UI
                    // is not an authorization boundary and a client can submit
                    // product IDs directly even when a category is hidden.
                    $category = Category::query()
                        ->lockForUpdate()
                        ->find($product->category_id);

                    if (!$category || !$category->is_active) {
                        throw ValidationException::withMessages([
                            "items.{$index}.product_id" => [
                                'Kategori produk tidak aktif.',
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

                // Check before multiplication: overflowing PHP integers
                // become floats and must never reach persisted financial fields.
                if (
                    $quantity < 1
                    || $unitPrice < 1
                    || $unitPrice > intdiv(PHP_INT_MAX - $subtotal, $quantity)
                ) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'Total transaksi terlalu besar.',
                        ],
                    ]);
                }

                $lineSubtotal = $unitPrice * $quantity;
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
                'user_id' => $request->user()->id,
                'action' => 'TRANSACTION_CREATED',
                'entity_type' => 'TRANSACTION',
                'entity_id' => $transaction->id,
                'metadata' => [
                    'invoice_number' => $transaction->invoice_number,
                    'sales_channel' => $transaction->sales_channel,
                    'item_count' => count($preparedItems),
                    'total' => $transaction->total,
                ],
                'created_at' => now(),
            ]);

            return $transaction;
        });

        return response()->json([
            'message' => 'Transaksi berhasil dibuat.',
            'data' => $transaction->load([
                'items.product:id,name',
                'payment:id,transaction_id,method,reference_number,paid_at',
            ]),
        ], 201);
    }
}