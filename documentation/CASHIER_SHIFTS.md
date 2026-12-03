# Cashier Shifts & Cash Drawer

## Tujuan

Setiap pembayaran CASH dan refund CASH harus terikat pada shift kasir yang sedang terbuka. Modul ini menyediakan pembukaan, pergerakan kas, penutupan, dan rekonsiliasi kas laci.

## Formula Saldo Ekspektasi

```text
Expected Cash =
  Opening Cash
  + Cash Sales
  + Cash In
  - Cash Refunds
  - Cash Out
```

Penjualan menambah kas sebesar nilai pembayaran bersih (`payment.amount`), bukan uang yang diserahkan pelanggan (`cash_received`), karena kembalian sudah dikeluarkan dari laci.

Refund tunai dicatat sebagai arus kas keluar pada shift yang memproses refund. Refund setelah shift lama ditutup harus diproses dari shift baru yang terbuka. Jika saldo laci tidak cukup, refund ditolak.

## Lifecycle

1. Kasir dengan `cash_shift.manage` membuka shift dengan modal awal.
2. Satu kasir hanya boleh memiliki satu shift OPEN pada satu waktu.
3. Pembayaran CASH memerlukan shift OPEN dan otomatis ditautkan ke shift tersebut.
4. Pembayaran QRIS/TRANSFER/GRAB_PLATFORM tidak menggunakan kas laci dan tidak memerlukan shift.
5. Kasir dapat mencatat pergerakan kas IN/OUT dengan alasan dan idempotency key.
6. Kas keluar dan refund tunai tidak boleh melebihi saldo kas ekspektasi.
7. Penutupan mengunci shift, menghitung saldo ekspektasi dari ledger server, menyimpan uang fisik aktual, dan menghitung variance.
8. Shift CLOSED tidak dapat menerima pembayaran tunai atau pergerakan kas tambahan.
9. Pengulangan permintaan penutupan yang identik oleh pengguna yang sama bersifat idempotent.

## Security & Data Integrity

- `cash_shift.view` membaca shift; `cash_shift.manage` membuka, mengelola pergerakan, dan menutup shift.
- `cash_shift.manage` mencakup akses baca.
- Kasir hanya dapat melihat dan mengelola shift miliknya sendiri. Owner dapat melihat dan mengelola seluruh shift.
- Backend mengunci actor dan shift serta memeriksa ulang permission di database.
- Shift memiliki UUID idempotency key dan hash payload yang terikat pada actor.
- Pergerakan kas juga memiliki idempotency key yang terikat pada actor, shift, jenis, nominal, dan alasan.
- Pembayaran tunai menyimpan `cash_shift_id`; refund tunai menyimpan shift yang mengeluarkan uang.
- Nilai Rupiah disimpan dan dihitung sebagai integer; API mengirim nominal sebagai string agar frontend tidak kehilangan presisi JavaScript.
- Cash ledger memakai saldo payment/refund dan cash movement yang tercatat di database; browser tidak mengirim atau menentukan saldo ekspektasi.
- Partial unique index pada PostgreSQL/SQLite mencegah dua shift OPEN untuk kasir yang sama; transaksi dan actor row lock menjadi lapisan serialisasi tambahan.
- Audit log mencatat pembukaan, pergerakan, dan penutupan shift.

## API

Semua endpoint membutuhkan Sanctum authentication.

| Method | Endpoint | Permission | Keterangan |
|---|---|---|---|
| GET | `/cash-shifts/current` | `cash_shift.view` | Shift OPEN milik pengguna saat ini |
| GET | `/cash-shifts` | `cash_shift.view` | Riwayat; staff hanya miliknya, Owner seluruhnya |
| GET | `/cash-shifts/{id}` | `cash_shift.view` | Detail dan pergerakan kas |
| POST | `/cash-shifts/open` | `cash_shift.manage` | Buka shift dengan idempotency key |
| POST | `/cash-shifts/{id}/movements` | `cash_shift.manage` | Catat kas IN/OUT |
| POST | `/cash-shifts/{id}/close` | `cash_shift.manage` | Tutup dan rekonsiliasi shift |

### Payment integration

- Payment method CASH wajib memiliki shift OPEN milik kasir yang sedang login.
- Payment method selain CASH tidak memerlukan shift dan menyimpan `cash_shift_id = null`.
- Refund offline menggunakan CASH dan wajib memiliki shift OPEN serta saldo laci yang cukup.

## Regression Tests

Test mencakup pembukaan dan idempotensi shift, replay lintas actor, pembatasan satu shift aktif, cash movement IN/OUT, pencegahan saldo negatif, formula penjualan/refund, penutupan dan variance, replay penutupan, akses owner vs kasir, pembayaran tunai tanpa shift, pembayaran non-tunai tanpa shift, serta refund tunai tanpa shift atau saldo cukup.
