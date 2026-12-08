<?php

use App\\Models\\Ingredient;
use App\\Support\\InventoryStockLedgerReconciler;
use Illuminate\\Foundation\\Inspiring;
use Illuminate\\Support\\Facades\\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('inventory:reconcile-stock-ledger {--ingredient= : Limit reconciliation to one ingredient ID}', function () {
    $rawIngredientId = $this->option('ingredient');
    $ingredientId = null;

    if ($rawIngredientId !== null) {
        $parsedId = filter_var($rawIngredientId, FILTER_VALIDATE_INT);

        if ($parsedId === false || $parsedId < 1) {
            $this->error('Option --ingredient harus berupa ID bilangan bulat positif.');

            return 2;
        }

        $ingredientId = $parsedId;

        if (!Ingredient::query()->whereKey($ingredientId)->exists()) {
            $this->error('Bahan baku dengan ID tersebut tidak ditemukan.');

            return 2;
        }
    }

    $report = app(InventoryStockLedgerReconciler::class)->reconcile($ingredientId);

    $this->info('Rekonsiliasi ledger persediaan (read-only)');
    $this->line('Bahan baku: ' . $report['total_ingredients']);
    $this->line('Bahan baku dengan ledger: ' . $report['tracked_ingredients']);
    $this->line('Saldo tanpa histori ledger: ' . $report['untracked_ingredients']);
    $this->line('Pergerakan diperiksa: ' . $report['movements_checked']);
    $this->line('Rantai terputus: ' . $report['chain_breaks']);
    $this->line('Selisih saldo akhir: ' . $report['current_stock_mismatches']);
    $this->line('Pergerakan tidak valid: ' . $report['invalid_movements']);

    foreach ($report['issues'] as $issue) {
        $this->line(sprintf(
            '[%s] ingredient #%s %s | movement #%s | %s',
            $issue['code'],
            $issue['ingredient_id'],
            $issue['ingredient_name'],
            $issue['movement_id'] ?? '-',
            json_encode($issue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        ));
    }

    if (
        $report['chain_breaks'] > 0
        || $report['current_stock_mismatches'] > 0
        || $report['invalid_movements'] > 0
    ) {
        $this->error('Ditemukan ketidaksesuaian ledger. Tidak ada saldo yang diubah.');

        return 1;
    }

    if ($report['untracked_ingredients'] > 0) {
        $this->warn('Ditemukan saldo tanpa histori ledger. Verifikasi sebagai saldo pembukaan/legacy.');
    } else {
        $this->info('Saldo persediaan konsisten dengan ledger.');
    }

    return 0;
})->purpose('Audit read-only kesinambungan ledger dan saldo bahan baku');
