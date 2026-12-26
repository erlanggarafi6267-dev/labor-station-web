# Customer Management

## Tujuan

Customer Management menyediakan direktori pelanggan opsional untuk membantu kasir memilih pelanggan saat checkout dan menyimpan hubungan transaksi tanpa menghilangkan dukungan nama pelanggan manual.

## Fitur

- Membuat dan memperbarui profil pelanggan.
- Menyimpan nama, nomor telepon E.164, email, dan catatan internal.
- Menormalisasi email ke lowercase dan memangkas whitespace.
- Menjaga nomor telepon dan email unik ketika diisi.
- Mencari dan memfilter pelanggan aktif/nonaktif.
- Menonaktifkan dan mengaktifkan kembali pelanggan tanpa menghapus riwayat transaksi.
- Memilih pelanggan terdaftar dari POS.
- Menyimpan customer ID dan snapshot nama pada transaksi.

## API

Seluruh endpoint menggunakan Sanctum dan permission.

| Method | Endpoint | Permission | Fungsi |
|---|---|---|---|
| GET | `/customers` | `customer.view` | Daftar, pencarian, filter, dan pagination |
| GET | `/customers/lookup` | `customer.view` | Lookup POS dengan payload minimal ID dan nama |
| GET | `/customers/{id}` | `customer.view` | Detail profil |
| POST | `/customers` | `customer.manage` | Membuat pelanggan |
| PUT | `/customers/{id}` | `customer.manage` | Memperbarui profil |
| PATCH | `/customers/{id}/status` | `customer.manage` | Mengaktifkan/nonaktifkan pelanggan |

Permission `customer.manage` mencakup kemampuan membaca direktori. Permission `customer.view` saja tidak memberikan akses mutasi.

## Integrasi POS

- POS menggunakan endpoint lookup yang hanya mengembalikan `id` dan `name`, bukan nomor telepon, email, atau catatan internal.
- Ketika customer ID dikirim, backend memeriksa permission pengguna, mengunci row pelanggan, memastikan pelanggan aktif, lalu mengambil nama dari database.
- Nama pelanggan yang dikirim oleh browser tidak dipercaya jika customer ID dipilih.
- Transaksi menyimpan `customer_id` dan `customer_name` sebagai snapshot.
- Jika tidak ada customer ID, kasir tetap dapat mengisi nama pelanggan manual.
- Data transaksi hanya memuat relasi pelanggan berupa ID dan nama; kontak pribadi tidak ikut diserialisasi.

## Privacy & Security

- Nomor telepon harus menggunakan format E.164, misalnya `+6281234567890`.
- Email disimpan lowercase agar aturan unik tidak bergantung kapitalisasi.
- Tidak ada hard-delete pelanggan melalui API; status nonaktif menjaga referensi dan riwayat transaksi.
- Perubahan profil dicatat pada audit log hanya dengan nama field yang berubah, bukan nilai nomor telepon atau email.
- Lookup POS menggunakan DTO minimal untuk mengurangi paparan data pribadi.
- Pemilihan customer ID membutuhkan permission `customer.view`; backend memeriksa permission sebelum melakukan lookup ID.
- Customer row dikunci selama perubahan status/profil dan pembuatan transaksi agar transaksi tidak terhubung ke pelanggan yang baru saja dinonaktifkan.
- Foreign key mencegah penghapusan customer yang masih direferensikan transaksi.

## Legacy & Compatibility

- `customer_id` nullable sehingga transaksi lama dan transaksi dengan nama pelanggan manual tetap valid.
- `customer_name` tetap disimpan sebagai snapshot agar perubahan nama profil tidak mengubah invoice lama.
- Tidak ada migrasi otomatis dari `customer_name` lama ke customer master karena nama lama mungkin tidak memiliki nomor telepon/email yang cukup untuk pencocokan aman.

## Regression Tests

Test mencakup normalisasi kontak, validasi E.164, uniqueness, partial update, status lifecycle, permission, guest access, minimal lookup payload, customer snapshot, inactive customer rejection, dan pembatasan data pribadi pada respons transaksi.
