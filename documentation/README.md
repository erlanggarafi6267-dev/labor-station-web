# Technical Documentation

Dokumentasi teknis LABOR_STATION.

## Documentation Index

| No. | Document | Description |
|---|---|---|
| 1 | [System Architecture](SYSTEM_ARCHITECTURE.md) | Arsitektur dan komponen sistem |
| 2 | [Database Design](DATABASE_DESIGN.md) | Struktur tabel dan relasi database |
| 3 | [API Documentation](API_DOCUMENTATION.md) | Endpoint dan komunikasi API |
| 4 | [User Roles](USER_ROLES.md) | Role dan hak akses pengguna |
| 5 | [Transaction Flow](TRANSACTION_FLOW.md) | Alur transaksi POS |
| 6 | [Security Deployment Checklist](SECURITY_DEPLOYMENT_CHECKLIST.md) | Checklist keamanan dan release gate production |
| 7 | [Inventory Consumption Design](INVENTORY_CONSUMPTION_DESIGN.md) | Desain snapshot pemakaian bahan baku dan restore refund; status implementasi dan release blocker |
| 8 | [UAT and Release Checklist](UAT_RELEASE_CHECKLIST.md) | Skenario penerimaan end-to-end POS, resep produk, penerimaan stok, concurrency staging, bukti, dan sign-off release |

| 9 | [Product Recipe and Inventory Receipt API](API_DOCUMENTATION.md) | Endpoint resep produk, saran pemakaian, penerimaan stok, idempotensi faktur, dan snapshot biaya |
| 10 | [Supplier Management](SUPPLIER_MANAGEMENT.md) | Direktori pemasok, hak akses, dan integrasi penerimaan stok |
| 11 | [Purchase Orders](PURCHASE_ORDERS.md) | Draft, persetujuan, penerimaan parsial, rekonsiliasi kuantitas, dan pembatalan pesanan |
| 12 | [Cashier Shifts](CASHIER_SHIFTS.md) | Shift kasir, ledger kas, refund tunai, dan rekonsiliasi penutupan |

## Project Components

- `../frontend/` — Next.js frontend.
- `../backend/` — Laravel REST API.
- `../` — Root monorepo.

## Documentation Guidelines

- Dokumentasi mengikuti implementasi kode terbaru.
- Perubahan database harus diikuti pembaruan dokumentasi database.
- Perubahan API harus diikuti pembaruan dokumentasi endpoint.
- Perubahan hak akses harus diikuti pembaruan dokumentasi pengguna.
- Jangan menyimpan credential atau informasi rahasia di dokumentasi.