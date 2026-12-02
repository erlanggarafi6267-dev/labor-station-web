# Promotions & Discounts

## Tujuan

Promotion Engine mengelola kode promosi dan menghitung diskon di backend. Browser hanya mengirim kode; nominal diskon, total akhir, kelayakan, periode, dan kuota selalu diverifikasi server.

## Aturan Diskon

- Satu kode promosi per transaksi; diskon tidak ditumpuk.
- Jenis diskon: persentase atau nominal tetap.
- Diskon persentase dapat memiliki batas maksimum.
- Minimum pembelian dihitung dari subtotal sebelum diskon.
- Diskon tidak boleh mengurangi total yang harus dibayar menjadi nol.
- Semua nilai uang memakai integer Rupiah; persentase memakai integer 1–100.
- Kode dinormalisasi ke uppercase dan hanya menerima huruf, angka, underscore, dan tanda hubung.

## Reservation & Usage Limit

Penggunaan kuota tidak langsung dianggap final saat transaksi dibuat:

1. Saat kode valid digunakan, backend membuat reservation berstatus `RESERVED` selama 15 menit.
2. Reservation aktif dihitung terhadap usage limit sehingga transaksi bersamaan tidak dapat melewati kuota.
3. Pembayaran berhasil mengubah reservation menjadi `REDEEMED`.
4. Pembatalan transaksi unpaid mengubah reservation menjadi `RELEASED`.
5. Reservation yang melewati 15 menit tidak lagi mengonsumsi kuota.
6. Jika pembayaran dilakukan setelah reservation kedaluwarsa, backend mengunci promosi dan memeriksa ulang periode serta kuota sebelum menyelesaikan pembayaran.
7. Refund setelah pembayaran tidak mengembalikan kuota promosi; redemption tetap tercatat untuk audit.

Semua perubahan transaksi, reservation, redemption, payment, dan audit log berada di dalam transaksi database yang sesuai. Row promosi dikunci saat reservation dibuat untuk menyerialisasi penggunaan kuota.

## API

Semua endpoint membutuhkan autentikasi Sanctum.

| Method | Endpoint | Permission | Fungsi |
|---|---|---|---|
| GET | `/promotions` | `promotion.view` | Daftar, pencarian, filter, dan usage count |
| GET | `/promotions/{id}` | `promotion.view` | Detail aturan promosi |
| POST | `/promotions` | `promotion.manage` | Membuat promosi |
| PUT | `/promotions/{id}` | `promotion.manage` | Memperbarui aturan |
| PATCH | `/promotions/{id}/status` | `promotion.manage` | Mengaktifkan/nonaktifkan |

Permission `promotion.manage` mencakup kemampuan membaca promosi. Permission baca tidak memberikan akses mutasi.

### Transaction request

Field opsional:

```json
{
  "promotion_code": "HEMAT10"
}
```

Backend memeriksa status aktif, waktu mulai/berakhir, minimum pembelian, usage limit, dan jenis diskon. Field `discount`, `total`, `promotion_id`, atau nilai finansial lain dari browser tidak digunakan untuk menentukan diskon.

## Data Integrity

- `transactions.discount` dan `transactions.total` disimpan sebagai hasil perhitungan server.
- `promotion_id` dan `promotion_code_snapshot` disimpan pada transaksi agar invoice lama tidak berubah ketika aturan promosi diedit.
- `promotion_redemptions` menyimpan kode snapshot, nominal diskon, aktor, status reservation, dan waktu finalisasi/pembatalan.
- Unique constraint memastikan satu redemption per transaksi.
- PostgreSQL memiliki check constraints untuk tipe diskon, batas persentase, tanggal, status lifecycle reservation, nominal redemption positif, dan konsistensi snapshot.
- Promosi tidak dihapus melalui API; nonaktifkan promosi agar riwayat redemption tetap utuh.

## Regression Tests

Test mencakup normalisasi kode, uniqueness, permission, persentase dan fixed discount, maksimum diskon, minimum belanja, kuota, kode inactive/expired/future, total nol, manipulasi discount payload, reservation expiry, cancellation release, payment finalization, dan snapshot setelah aturan promosi diubah.
