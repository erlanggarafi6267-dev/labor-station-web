<?php

namespace Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'Melihat Produk', 'slug' => 'product.view'],
            ['name' => 'Menambah Produk', 'slug' => 'product.create'],
            ['name' => 'Mengubah Produk', 'slug' => 'product.update'],
            ['name' => 'Mengubah Harga Produk', 'slug' => 'product.price.update'],
            ['name' => 'Menghapus Produk', 'slug' => 'product.delete'],
            ['name' => 'Mengubah Ketersediaan Produk', 'slug' => 'product.status.update'],

            ['name' => 'Mengelola Kategori', 'slug' => 'category.manage'],

            ['name' => 'Melihat Transaksi', 'slug' => 'transaction.view'],
            ['name' => 'Membuat Transaksi', 'slug' => 'transaction.create'],
            ['name' => 'Mengelola Pembayaran', 'slug' => 'transaction.payment'],
            ['name' => 'Memproses Refund Transaksi', 'slug' => 'transaction.refund'],
            ['name' => 'Mengubah Status Pesanan', 'slug' => 'transaction.status.update'],

            ['name' => 'Melihat Pengeluaran', 'slug' => 'expense.view'],
            ['name' => 'Menambah Pengeluaran', 'slug' => 'expense.create'],
            ['name' => 'Mengubah Pengeluaran', 'slug' => 'expense.update'],
            ['name' => 'Menghapus Pengeluaran', 'slug' => 'expense.delete'],

            ['name' => 'Melihat Audit Log', 'slug' => 'audit.view'],
            ['name' => 'Mengatur Permission Pengguna', 'slug' => 'permission.manage'],

            ['name' => 'Melihat Inventaris', 'slug' => 'inventory.view'],
            ['name' => 'Mengelola Data Bahan Baku', 'slug' => 'inventory.manage'],
            ['name' => 'Mengelola Pergerakan Stok', 'slug' => 'inventory.stock.manage'],

            ['name' => 'Melihat Data Pemasok', 'slug' => 'supplier.view'],
            ['name' => 'Mengelola Data Pemasok', 'slug' => 'supplier.manage'],

            ['name' => 'Melihat Purchase Order', 'slug' => 'purchase_order.view'],
            ['name' => 'Mengelola Purchase Order', 'slug' => 'purchase_order.manage'],
            ['name' => 'Menyetujui Purchase Order', 'slug' => 'purchase_order.approve'],

            ['name' => 'Melihat Shift Kasir', 'slug' => 'cash_shift.view'],
            ['name' => 'Mengelola Shift Kasir dan Kas Laci', 'slug' => 'cash_shift.manage'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(
                ['slug' => $permission['slug']],
                ['name' => $permission['name']]
            );
        }
    }
}