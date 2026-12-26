# Stock Opname

## Tujuan

Stock Opname mencatat hasil hitung fisik bahan baku, membandingkannya dengan saldo sistem, dan menerapkan selisih melalui stock movement `ADJUSTMENT` yang dapat diaudit.

## Lifecycle

1. Pengguna dengan `inventory.stock.manage` membuat draft berisi bahan aktif dan hasil hitung fisik.
2. Backend mengunci bahan baku saat membuat draft, lalu menyimpan snapshot nama, satuan, saldo sistem, hasil fisik, dan selisih.
3. Draft tidak mengubah saldo stok. Draft bersifat immutable; jika hasil hitung salah, batalkan dan buat draft baru.
4. Sebelum finalisasi, backend mengunci seluruh bahan berdasarkan urutan ID dan memastikan saldo sistem belum berubah sejak snapshot.
5. Jika ada saldo yang berubah, finalisasi ditolak dengan HTTP 409. Tidak ada adjustment parsial; buat hitung ulang.
6. Jika snapshot masih valid, backend menerapkan seluruh selisih dalam satu transaksi database. Hanya item yang berbeda yang menghasilkan movement `ADJUSTMENT`.
7. Status menjadi `FINALIZED`; finalisasi ulang idempotent dan tidak membuat movement ganda.
8. Draft dapat dibatalkan. Draft yang dibatalkan tidak dapat difinalisasi.

## Data Integrity & Security

- `inventory.view` untuk melihat daftar dan detail.
- `inventory.stock.manage` untuk membuat, finalisasi, dan membatalkan draft.
- Permission diperiksa kembali terhadap user dan role yang tersimpan di database; frontend hanya mengatur tampilan.
- Request creation memakai UUID idempotency key dan hash payload yang terikat ke aktor pembuat. Key yang sama dengan payload berbeda atau replay dari aktor lain ditolak HTTP 409.
- Bahan baku harus aktif, unik dalam satu dokumen, dan kuantitas harus non-negatif dengan presisi maksimum 3 desimal.
- Semua kalkulasi stok menggunakan integer milli-units, bukan floating point.
- Snapshot yang stale menggagalkan seluruh finalisasi, bukan hanya item yang berubah.
- Setiap pembuatan, finalisasi, dan pembatalan memiliki audit log.
- Dokumen dan item tidak dihapus melalui API; foreign key menjaga jejak historis.

## API

Semua endpoint membutuhkan Sanctum authentication.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/inventory/opnames` | `inventory.view` | Daftar dan filter status |
| GET | `/inventory/opnames/{id}` | `inventory.view` | Detail snapshot dan adjustment |
| POST | `/inventory/opnames` | `inventory.stock.manage` | Buat draft |
| POST | `/inventory/opnames/{id}/finalize` | `inventory.stock.manage` | Terapkan selisih secara atomik |
| PATCH | `/inventory/opnames/{id}/cancel` | `inventory.stock.manage` | Batalkan draft |

Contoh payload:

```json
{
  "idempotency_key": "UUID",
  "counted_at": "2026-12-03T20:00:00+07:00",
  "notes": "Hitung fisik setelah tutup operasional",
  "items": [
    {
      "ingredient_id": 12,
      "counted_quantity": "4.500"
    }
  ]
}
```

Nilai `system_quantity`, `difference_quantity`, dan saldo akhir dihitung oleh backend. Browser tidak dapat menentukan saldo akhir.

## Regression Tests

Test mencakup draft tanpa perubahan saldo, adjustment multi-item atomik, no-op untuk item tanpa selisih, finalisasi idempotent, stale snapshot 409 tanpa partial write, pembatalan, idempotency conflict, duplicate ingredient, precision validation, read-only viewer, dan server-side permission recheck.
