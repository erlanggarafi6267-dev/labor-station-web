# API Documentation — LABOR_STATION

## 1. Overview

Dokumen ini menjelaskan endpoint API yang tersedia pada backend LABOR_STATION.

Backend menggunakan Laravel dan menyediakan REST API untuk autentikasi, pengelolaan produk, kategori, transaksi, pembayaran, pengeluaran, dashboard pemilik, serta pengaturan hak akses pengguna.

## 2. Base URL

Base URL mengikuti alamat backend yang digunakan pada lingkungan pengembangan atau deployment.

```text
http://localhost:8000/api
```

## 3. Authentication

API menggunakan Laravel Sanctum untuk autentikasi.

Endpoint login dapat diakses tanpa autentikasi. Endpoint lain yang berada di dalam middleware `auth:sanctum` membutuhkan autentikasi pengguna.

### Login

| Method | Endpoint | Keterangan |
|---|---|---|
| POST | `/login` | Melakukan login pengguna |

Login memiliki pembatasan percobaan menggunakan middleware throttle sebanyak 5 permintaan per menit.

### Authenticated User

| Method | Endpoint | Middleware | Keterangan |
|---|---|---|---|
| POST | `/logout` | `auth:sanctum` | Mengakhiri sesi autentikasi |
| GET | `/me` | `auth:sanctum` | Mendapatkan informasi pengguna yang sedang login |

## 4. Product API

### Product Catalog

| Method | Endpoint | Middleware | Keterangan |
|---|---|---|---|
| GET | `/products` | `auth:sanctum`, `product.view` | Melihat katalog produk |

### Product Management

| Method | Endpoint | Middleware | Keterangan |
|---|---|---|---|
| GET | `/owner/products` | `auth:sanctum`, `product.view` | Melihat daftar produk |
| POST | `/owner/products` | `auth:sanctum`, `product.create` | Menambahkan produk |
| GET | `/owner/products/{id}` | `auth:sanctum`, `product.view` | Melihat detail produk |
| PUT | `/owner/products/{id}` | `auth:sanctum` | Memperbarui produk |
| DELETE | `/owner/products/{id}` | `auth:sanctum`, `product.delete` | Menghapus produk |

Pembaruan produk menggunakan autentikasi. Pemeriksaan izin tambahan dilakukan pada lapisan aplikasi sesuai implementasi controller.

## 5. Category API

Seluruh endpoint kategori menggunakan middleware autentikasi dan izin `category.manage`.

| Method | Endpoint | Keterangan |
|---|---|---|
| GET | `/owner/categories` | Melihat daftar kategori |
| POST | `/owner/categories` | Menambahkan kategori |
| GET | `/owner/categories/{id}` | Melihat detail kategori |
| PUT | `/owner/categories/{id}` | Memperbarui kategori |
| DELETE | `/owner/categories/{id}` | Menghapus kategori |

## 6. Transaction API

| Method | Endpoint | Middleware | Keterangan |
|---|---|---|---|
| GET | `/transactions` | `auth:sanctum`, `transaction.view` | Melihat daftar transaksi |
| POST | `/transactions` | `auth:sanctum`, `transaction.create` | Membuat transaksi |
| GET | `/transactions/{id}` | `auth:sanctum`, `transaction.view` | Melihat detail transaksi |
| POST | `/transactions/{id}/payment` | `auth:sanctum`, `transaction.payment` | Mencatat pembayaran |
| PATCH | `/transactions/{id}/status` | `auth:sanctum`, `transaction.status.update` | Memperbarui status pesanan |
| POST | `/transactions/{id}/complete` | `auth:sanctum`, `role:owner` | Menyelesaikan pesanan READY + PAID dan mencatat pemakaian bahan baku secara atomik |
| POST | `/transactions/{id}/refund` | `auth:sanctum`, `transaction.refund` | Refund penuh transaksi OFFLINE dan memulihkan snapshot pemakaian stok |
| POST | `/transactions/{id}/payout` | `auth:sanctum`, `role:owner` | Mengelola pencatatan payout GrabFood |

Transaksi mendukung kanal penjualan Offline dan GrabFood.

### Owner completion payload

`POST /transactions/{id}/complete` menerima array `usages`. Setiap baris berisi `transaction_item_id`, `ingredient_id`, dan `quantity` dalam format desimal maksimal 3 angka pecahan. Kuantitas adalah total pemakaian untuk baris item transaksi tersebut, bukan nilai per unit item.

```json
{
  "usages": [
    {
      "transaction_item_id": 123,
      "ingredient_id": 8,
      "quantity": "1.250"
    }
  ]
}
```

Kirim `usages: []` jika Owner mengonfirmasi tidak ada bahan baku inventaris yang dipakai. Endpoint mengunci transaksi dan bahan baku, mengurangi stok, membuat snapshot, menulis audit log, dan mengubah status menjadi COMPLETED dalam satu database transaction. Endpoint status generik tidak dapat digunakan untuk melewati workflow ini.

Refund OFFLINE mengembalikan jumlah dan satuan dari snapshot pemakaian asli. Refund tidak mengubah order status; order yang selesai tetap COMPLETED dan payment status menjadi REFUNDED. Jika tidak ada pemakaian yang tercatat, sistem tetap menyimpan keputusan restorasi nol agar retry idempotent.

Item transaksi menyimpan snapshot nama produk, harga, kuantitas, subtotal, serta pilihan temperatur apabila tersedia. Pilihan temperatur seperti Hot atau Iced disimpan pada item transaksi, bukan sebagai produk dan harga yang berbeda.

## 7. Product Recipe API

Resep bersifat opsional dan dikelola Owner. Template menyimpan kuantitas bahan per satu produk, termasuk varian temperatur bila produk menyediakan HOT/ICED. Perubahan resep tidak mengubah saldo stok maupun transaksi historis.

| Method | Endpoint | Middleware / Authorization | Keterangan |
|---|---|---|---|
| GET | `/owner/products/{id}/recipe` | `auth:sanctum`, `role:owner` | Mengambil resep aktif produk |
| PUT | `/owner/products/{id}/recipe` | `auth:sanctum`, `role:owner` | Mengganti seluruh baris resep; array kosong menghapus template |

Contoh payload produk minuman:

```json
{
  "recipes": [
    {
      "ingredient_id": 8,
      "temperature_key": "HOT",
      "quantity_per_unit": "1.250"
    },
    {
      "ingredient_id": 8,
      "temperature_key": "ICED",
      "quantity_per_unit": "1.750"
    }
  ]
}
```

Untuk produk tanpa opsi temperatur, gunakan `temperature_key: "ALL"`. Untuk produk dengan opsi temperatur, tiap baris harus mengikuti salah satu opsi produk. Kombinasi ingredient dan varian temperatur unik. Kuantitas disimpan sebagai DECIMAL(14,3), berupa string dan lebih besar dari nol. Hanya bahan baku aktif yang dapat dipilih.

## 8. Recipe-based Inventory Suggestions

| Method | Endpoint | Middleware / Authorization | Keterangan |
|---|---|---|---|
| GET | `/transactions/{id}/inventory-suggestions` | `auth:sanctum`, `role:owner` | Menghitung saran pemakaian per item transaksi dari recipe template |

Endpoint saran hanya tersedia untuk transaksi READY + PAID dengan pembayaran yang cocok dan belum memiliki keputusan pemakaian inventaris. Nilai saran dihitung dari `quantity_per_unit × transaction_item.quantity` menggunakan integer milli-units. Endpoint ini read-only: tidak membuat stock movement, consumption snapshot, audit event, pengurangan stok, atau perubahan status pesanan.

Saran hanya mengisi draft di UI. Owner wajib meninjau, mengubah bila pemakaian aktual berbeda, lalu mengonfirmasi melalui `POST /transactions/{id}/complete`. Endpoint completion tetap memvalidasi setiap item, ingredient, stok tersedia, dan status transaksi; tidak mempercayai payload saran dari browser. Produk tanpa resep tetap dapat dicatat manual atau dikonfirmasi nol pemakaian.

## 9. Inventory Receipt API

Penerimaan stok mencatat pembelian bahan baku dari pemasok. Dokumen penerimaan, detail harga, saldo bahan baku, stock movement IN, dan audit log disimpan atomik.

| Method | Endpoint | Middleware / Authorization | Keterangan |
|---|---|---|---|
| GET | `/inventory/receipts` | `auth:sanctum`, `inventory.view` | Riwayat penerimaan stok dengan pagination dan pencarian |
| GET | `/inventory/receipts/{id}` | `auth:sanctum`, `inventory.view` | Detail dokumen dan snapshot pergerakan stok |
| POST | `/inventory/receipts` | `auth:sanctum`, `inventory.stock.manage` | Mencatat penerimaan dan menambah saldo stok atomik |

Contoh payload:

```json
{
  "idempotency_key": "550e8400-e29b-41d4-a716-446655440000",
  "supplier_name": "Supplier Kopi Nusantara",
  "supplier_invoice_number": "INV-2026-001",
  "received_at": "2026-12-01T09:30:00+07:00",
  "notes": "Pembelian bahan baku mingguan",
  "items": [
    {
      "ingredient_id": 8,
      "quantity": "2.500",
      "unit_cost": "12000.00"
    }
  ]
}
```

Aturan integritas:

- Kuantitas harus berupa string desimal non-negatif dengan maksimal 3 angka pecahan dan lebih besar dari nol.
- Harga satuan Rupiah dikirim sebagai string dengan maksimal 2 angka pecahan; nilai total dihitung ulang oleh backend dengan aritmetika integer, bukan harga total dari browser.
- Satu ingredient hanya boleh muncul sekali pada satu dokumen penerimaan.
- Setiap request wajib membawa `idempotency_key` UUID. Pengiriman ulang key dan payload yang sama mengembalikan dokumen yang sama tanpa menambah stok lagi; penggunaan key yang sama untuk payload berbeda ditolak dengan HTTP 409.
- Nomor faktur yang sama untuk nama pemasok yang sama dinormalisasi huruf kecil dan ditolak oleh pemeriksaan aplikasi serta unique constraint database.
- Ingredient dikunci berdasarkan urutan ID; actor dan permission diperiksa kembali dalam transaksi database yang sama.
- Penerimaan menambah saldo, membuat stock movement IN, menyimpan snapshot nama/unit/harga/kuantitas, dan membuat audit log dalam satu transaksi.
- Dokumen penerimaan bersifat immutable melalui API; koreksi dilakukan melalui proses adjustment stok yang tercatat, bukan mengedit histori pembelian.
- `request_hash` disimpan untuk mengikat idempotency key ke payload bisnis yang sudah dinormalisasi; hash tidak dikirim kembali ke client.

## 10. Expense API

| Method | Endpoint | Middleware / Authorization | Keterangan |
|---|---|---|---|
| GET | `/expense-categories` | `auth:sanctum`; controller requires `expense.view`, `expense.create`, or `expense.update` | Mengambil kategori aktif untuk form pengeluaran |
| GET | `/expenses` | `auth:sanctum`, `expense.view` | Melihat daftar pengeluaran |
| POST | `/expenses` | `auth:sanctum`, `expense.create` | Menambahkan pengeluaran |
| GET | `/expenses/{id}` | `auth:sanctum`, `expense.view` | Melihat detail pengeluaran |
| PUT | `/expenses/{id}` | `auth:sanctum`, `expense.update` | Memperbarui pengeluaran |
| DELETE | `/expenses/{id}` | `auth:sanctum`, `expense.delete` | Menghapus pengeluaran |

The category endpoint returns only `id`, `name`, and `slug` for active categories. It rechecks the authenticated user's persisted permissions while holding the user row lock. Owner access follows the backend Owner permission rule. Seed the initial category list with `php artisan db:seed --class=ExpenseCategorySeeder`.

The expense list supports optional `category_id`, `date_from`, `date_to`, and `search` query parameters. Search is parameterized and case-insensitive across description and notes. Create and update payloads accept `expense_category_id`, `description`, integer `amount` (Rupiah), `expense_date`, and optional `notes`. The actor's user ID is always taken from the authenticated server-side session, not from the request body.

## 11. Owner API

Endpoint berikut menggunakan autentikasi dan pembatasan role `owner`.

| Method | Endpoint | Middleware | Keterangan |
|---|---|---|---|
| GET | `/owner/dashboard` | `auth:sanctum`, `role:owner` | Mendapatkan data dashboard pemilik |
| GET | `/owner/reports?date_from=YYYY-MM-DD&date_to=YYYY-MM-DD` | `auth:sanctum`, `role:owner` | Laporan transaksi, pembayaran, refund, payout GrabFood, pengeluaran, status pesanan, dan produk teratas |
| GET | `/owner/audit-logs` | `auth:sanctum`, `role:owner` | Melihat daftar audit log |
| GET | `/owner/audit-logs/{id}` | `auth:sanctum`, `role:owner` | Melihat detail audit log |
| GET | `/owner/users` | `auth:sanctum`, `role:owner` | Melihat daftar pengguna |
| GET | `/owner/users/{userId}/permissions` | `auth:sanctum`, `role:owner` | Melihat izin pengguna |
| PUT | `/owner/users/{userId}/permissions` | `auth:sanctum`, `role:owner` | Memperbarui izin pengguna |

### Report date attribution

The report period is required and limited to 367 calendar days. Each metric uses its source event date rather than forcing every metric onto transaction creation date:

- Sales and order statuses: `transactions.created_at`; CANCELLED orders are excluded from sales totals but retained in status counts.
- Payment confirmations: `payments.paid_at`. GrabFood platform confirmation is not the same as payout received.
- Refunds: `refunds.refunded_at`.
- GrabFood payouts: `transactions.payout_date`, only records with `payout_status = PAID_OUT`.
- Expenses: `expenses.expense_date`.
- Top products: transaction item snapshots for non-cancelled transactions created in the period.

The report does not calculate net profit because verified COGS data is not currently available. The API does not expose customer names or other unnecessary personal data in report aggregates.

## 9. Authorization

Sistem menggunakan dua lapisan pengaturan akses:

1. **Role** — menentukan kelompok atau kedudukan pengguna dalam sistem.
2. **Permission** — menentukan tindakan yang boleh dilakukan oleh pengguna.

Beberapa endpoint menggunakan middleware permission secara langsung, sedangkan endpoint tertentu melakukan pemeriksaan izin di dalam controller.

Pemilik memiliki akses khusus melalui middleware `role:owner`.

## 10. API Modules

| Modul | Fungsi |
|---|---|
| Authentication | Login, logout, dan informasi pengguna |
| Product | Katalog dan pengelolaan produk |
| Category | Pengelolaan kategori |
| Transaction | Pembuatan dan pengelolaan transaksi |
| Payment | Pencatatan pembayaran |
| Order Status | Pembaruan status pesanan |
| GrabFood Payout | Pencatatan payout GrabFood |
| Expense | Pengelolaan pengeluaran |
| Dashboard | Data ringkasan pemilik |
| Audit Log | Riwayat aktivitas sistem |
| User Permission | Pengelolaan hak akses pengguna |

## 11. Notes

- Semua endpoint selain login memerlukan autentikasi sesuai middleware yang diterapkan.
- Endpoint tertentu memerlukan role atau permission khusus.
- `{id}` merupakan parameter identitas data yang dituju.
- Dokumentasi ini merangkum endpoint dan middleware berdasarkan definisi route backend.
- Format request, response, validasi, dan contoh payload perlu disesuaikan dengan implementasi masing-masing controller sebelum dijadikan kontrak API final.


## 12. Purchase Order API

Semua endpoint membutuhkan autentikasi Sanctum dan permission sesuai tabel.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/purchase-orders/lookups` | `purchase_order.view` | Referensi pemasok aktif dan bahan baku aktif, tanpa data kontak |
| GET | `/purchase-orders` | `purchase_order.view` | Daftar, pencarian, filter status, dan pagination |
| GET | `/purchase-orders/{id}` | `purchase_order.view` | Detail item dan sisa kuantitas |
| POST | `/purchase-orders` | `purchase_order.manage` | Membuat draft dengan idempotency key |
| PUT | `/purchase-orders/{id}` | `purchase_order.manage` | Mengubah draft saja |
| PATCH | `/purchase-orders/{id}/approve` | `purchase_order.approve` | Menyetujui draft |
| PATCH | `/purchase-orders/{id}/cancel` | `purchase_order.manage` | Membatalkan draft, approved, atau partial receipt |

Purchase order dibuat sebagai `DRAFT`. Hanya pengguna dengan `purchase_order.approve` yang dapat menyetujui. Pesanan yang telah disetujui dapat diterima sebagian melalui `POST /inventory/receipts` dengan `purchase_order_id` dan `items[].purchase_order_item_id`. Server mengambil pemasok, bahan, dan harga dari snapshot PO; browser hanya mengirim kuantitas yang diterima. Kuantitas tidak boleh melebihi sisa pesanan.

Status otomatis berubah menjadi `PARTIALLY_RECEIVED` atau `RECEIVED`. Pembatalan setelah penerimaan parsial mempertahankan kuantitas dan riwayat penerimaan yang telah terjadi, serta memblokir penerimaan lanjutan.

Detail aturan dan state machine tersedia di [Purchase Orders](PURCHASE_ORDERS.md).

## 13. Cashier Shift & Drawer API

Semua endpoint membutuhkan autentikasi Sanctum.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/cash-shifts/current` | `cash_shift.view` | Shift aktif pengguna saat ini |
| GET | `/cash-shifts` | `cash_shift.view` | Riwayat shift; staff hanya miliknya, Owner seluruhnya |
| GET | `/cash-shifts/{id}` | `cash_shift.view` | Detail dan pergerakan kas |
| POST | `/cash-shifts/open` | `cash_shift.manage` | Membuka shift dengan UUID idempotency key |
| POST | `/cash-shifts/{id}/movements` | `cash_shift.manage` | Mencatat kas IN/OUT |
| POST | `/cash-shifts/{id}/close` | `cash_shift.manage` | Menutup dan merekonsiliasi shift |

Permission `cash_shift.manage` mencakup akses baca. Setiap kasir hanya dapat mengelola shift sendiri; Owner dapat mengelola seluruh shift.

Pembayaran method CASH wajib ditautkan ke shift OPEN kasir. Pembayaran non-tunai tidak memerlukan shift. Refund offline menggunakan CASH, sehingga membutuhkan shift OPEN dan saldo kas yang cukup.

Saldo ekspektasi dihitung server dari modal awal + pembayaran CASH + kas masuk - refund CASH - kas keluar. API mengirim nominal Rupiah sebagai string integer untuk mempertahankan presisi. Browser tidak menentukan saldo ekspektasi atau variance.

Detail lifecycle tersedia di [Cashier Shifts](CASHIER_SHIFTS.md).
