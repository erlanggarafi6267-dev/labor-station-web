# Cashier Shift & Cash Drawer

## Tujuan

Modul ini mencatat siklus kerja kasir dan rekonsiliasi uang tunai per shift. Setiap pembayaran tunai, refund tunai, kas masuk, dan kas keluar harus dapat ditelusuri ke shift yang bertanggung jawab.

## Siklus Operasional

1. Kasir menghitung uang fisik dan membuka shift dengan nominal modal awal.
2. Pembayaran `CASH` hanya dapat diproses ketika kasir memiliki shift berstatus `OPEN`. Payment menyimpan `cashier_shift_id`.
3. Kas masuk dan kas keluar dicatat dengan nominal, jenis, alasan, pengguna pencatat, waktu, dan idempotency key.
4. Refund offline dibayarkan secara tunai, dicatat sebagai arus kas keluar pada shift aktif kasir yang memproses refund. Refund ditolak jika saldo laci tidak mencukupi.
5. Saat penutupan, kasir memasukkan uang fisik hasil hitung. Sistem menyimpan saldo seharusnya, nominal fisik, dan selisih.

## Formula Rekonsiliasi

```text
Saldo seharusnya =
    Modal awal
  + Total payment CASH yang terhubung ke shift
  + Total pergerakan kas IN
  - Total pergerakan kas OUT
```

Nilai payment yang menambah laci adalah `payments.amount`, bukan `cash_received`. Uang kembalian sudah dikurangkan dari nominal transaksi dan tidak boleh dihitung sebagai pemasukan tambahan.

```text
Selisih = Uang fisik hasil hitung - Saldo seharusnya
```

- Selisih positif: uang fisik lebih besar dari saldo sistem.
- Selisih negatif: uang fisik lebih kecil dari saldo sistem.
- Selisih nol: rekonsiliasi cocok.

## API

Semua endpoint membutuhkan autentikasi Sanctum.

| Method | Endpoint | Permission | Fungsi |
|---|---|---|---|
| GET | `/cashier-shifts/current` | `cashier_shift.view` | Shift aktif milik pengguna |
| GET | `/cashier-shifts` | `cashier_shift.view` | Riwayat shift; Owner dapat melihat semua |
| GET | `/cashier-shifts/{id}` | `cashier_shift.view` | Detail shift dan buku kas |
| POST | `/cashier-shifts/open` | `cashier_shift.manage` | Membuka shift |
| POST | `/cashier-shifts/{id}/close` | `cashier_shift.manage` | Menutup dan merekonsiliasi shift |
| POST | `/cashier-shifts/{id}/movements` | `cashier_shift.manage` | Mencatat kas masuk/keluar |

Permission `cashier_shift.manage` secara implisit mencakup kemampuan melihat shift. Permission baca tidak memberikan kemampuan mengubah data.

### Open shift

```json
{
  "opening_cash": 100000,
  "opening_notes": "Modal awal shift pagi"
}
```

### Cash movement

```json
{
  "type": "OUT",
  "amount": 25000,
  "reason": "Pembelian uang kembalian",
  "idempotency_key": "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa"
}
```

Idempotency key harus UUID. Pengiriman ulang key dan payload yang sama mengembalikan ledger entry sebelumnya tanpa membuat mutasi kedua. Penggunaan key yang sama dengan payload berbeda menghasilkan HTTP 409.

### Close shift

```json
{
  "closing_cash": 125000,
  "closing_notes": "Kas sesuai hasil hitung"
}
```

## Security & Integrity

- Setiap mutasi mengunci row pengguna terlebih dahulu untuk menyelaraskan operasi dengan perubahan permission.
- Shift dikunci selama pembayaran, refund, movement, atau penutupan agar saldo tidak dihitung dari ledger yang berubah bersamaan.
- Query detail, close, dan movement membatasi shift ke pemiliknya sebelum lookup ID. Owner dapat mengakses lintas kasir.
- PostgreSQL dan SQLite menggunakan partial unique index untuk membatasi satu shift OPEN per pengguna. Lock row pengguna tetap digunakan sebagai lapisan transaksi.
- Foreign key mencegah penghapusan shift yang masih direferensikan payment, refund, atau cash movement.
- Refund dan cash movement dibuat dalam satu transaksi database.
- Setiap pembukaan, penutupan, pergerakan kas, pembayaran, dan refund dicatat pada audit log.
- Nominal uang dibatasi pada rentang integer BIGINT bertanda agar konsisten dengan PostgreSQL.
- Cash movement manual memakai idempotency key dan fingerprint payload untuk mencegah double submit.

## Legacy Data

Payment dan refund yang sudah ada sebelum modul ini dipasang memiliki `cashier_shift_id = NULL`. Data tersebut tidak otomatis dipindahkan ke shift baru dan tidak dihitung pada saldo shift baru. Jangan melakukan backfill tanpa rekonsiliasi bisnis yang disetujui.

## Test Coverage

Regression tests mencakup pembukaan shift, penolakan shift ganda, pembayaran tunai tanpa shift, kas masuk/keluar, saldo negatif, idempotency, rekonsiliasi dan selisih, refund tanpa shift, refund melebihi saldo laci, isolasi antar kasir, permission, dan guest access.
