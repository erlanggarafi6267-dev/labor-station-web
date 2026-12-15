<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OwnerDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', 'in:today,week,month'],
        ]);

        $period = $validated['period'] ?? 'today';
        $now = now();

        [$start, $end] = match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'week' => [$now->copy()->startOfWeek(), $now->copy()->endOfWeek()],
            'month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };

        $startDate = $start->toDateString();
        $endDate = $end->toDateString();

        // Sales are recognized on transaction creation date and exclude cancellations.
        $salesTransactions = Transaction::query()
            ->whereBetween('created_at', [$start, $end])
            ->where('order_status', '!=', 'CANCELLED');

        $offlineSales = (clone $salesTransactions)
            ->where('sales_channel', 'OFFLINE')
            ->sum('total');

        $grabFoodSales = (clone $salesTransactions)
            ->where('sales_channel', 'GRABFOOD')
            ->sum('total');

        // Operational status counts include cancelled orders: this is a volume metric,
        // not a revenue metric. Keep the same transaction-created period.
        $transactionStatusCounts = Transaction::query()
            ->whereBetween('created_at', [$start, $end])
            ->select('order_status', DB::raw('COUNT(*) as total'))
            ->groupBy('order_status')
            ->pluck('total', 'order_status')
            ->map(fn ($total) => (int) $total)
            ->all();

        // Payment confirmation is grouped by the actual payment timestamp.
        // GrabFood platform confirmation remains distinct from owner cash receipt.
        $paymentTotals = DB::table('payments')
            ->join('transactions', 'payments.transaction_id', '=', 'transactions.id')
            ->whereBetween('payments.paid_at', [$start, $end])
            ->where('transactions.order_status', '!=', 'CANCELLED')
            ->select(
                'transactions.sales_channel',
                DB::raw('SUM(payments.amount) as total')
            )
            ->groupBy('transactions.sales_channel')
            ->pluck('total', 'sales_channel');

        // GrabFood payout is grouped by payout timestamp, not transaction creation.
        $payouts = Transaction::query()
            ->where('sales_channel', 'GRABFOOD')
            ->where('payout_status', 'PAID_OUT')
            ->whereBetween('payout_date', [$start, $end]);

        $platformDeduction = (clone $payouts)->sum('platform_deduction');
        $netPayout = (clone $payouts)->sum('net_payout');
        $totalPayoutTransactions = (clone $payouts)->count();

        // Expenses use their accounting date (date-only column).
        $totalExpenses = Expense::query()
            ->whereNull('voided_at')
            ->whereDate('expense_date', '>=', $startDate)
            ->whereDate('expense_date', '<=', $endDate)
            ->sum('amount');

        // Preserve catalog product identity; manual items remain grouped by snapshot.
        // This avoids merging distinct catalog products that happen to share a name.
        $bestSellers = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->whereBetween('transactions.created_at', [$start, $end])
            ->where('transactions.order_status', '!=', 'CANCELLED')
            ->select(
                'transaction_items.product_id',
                'transaction_items.item_type',
                'transaction_items.product_name_snapshot',
                DB::raw('SUM(transaction_items.quantity) as total_quantity'),
                DB::raw('SUM(transaction_items.subtotal) as total_sales')
            )
            ->groupBy(
                'transaction_items.product_id',
                'transaction_items.item_type',
                'transaction_items.product_name_snapshot'
            )
            ->orderByDesc('total_quantity')
            ->orderBy('transaction_items.product_name_snapshot')
            ->limit(5)
            ->get();

        return response()->json([
            'message' => 'Dashboard Owner berhasil diambil.',
            'period' => [
                'filter' => $period,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'sales_basis' => 'transactions.created_at',
                'payment_basis' => 'payments.paid_at',
                'payout_basis' => 'transactions.payout_date',
                'expense_basis' => 'expenses.expense_date',
            ],
            'sales' => [
                'offline' => (int) $offlineSales,
                'grabfood' => (int) $grabFoodSales,
                'gross_total' => (int) $offlineSales + (int) $grabFoodSales,
            ],
            'customer_payment_confirmations' => [
                'offline' => (int) ($paymentTotals['OFFLINE'] ?? 0),
                'grabfood_platform' => (int) ($paymentTotals['GRABFOOD'] ?? 0),
                'total' => (int) ($paymentTotals['OFFLINE'] ?? 0)
                    + (int) ($paymentTotals['GRABFOOD'] ?? 0),
            ],
            'grabfood_payout' => [
                'total_transactions' => $totalPayoutTransactions,
                'platform_deduction' => (int) $platformDeduction,
                'net_payout_received' => (int) $netPayout,
            ],
            'expenses' => [
                'total' => (int) $totalExpenses,
            ],
            'transactions' => [
                'total' => (int) array_sum($transactionStatusCounts),
                'unpaid' => (clone $salesTransactions)->where('payment_status', 'UNPAID')->count(),
                'order_statuses' => [
                    'NEW' => $transactionStatusCounts['NEW'] ?? 0,
                    'PREPARING' => $transactionStatusCounts['PREPARING'] ?? 0,
                    'READY' => $transactionStatusCounts['READY'] ?? 0,
                    'COMPLETED' => $transactionStatusCounts['COMPLETED'] ?? 0,
                    'CANCELLED' => $transactionStatusCounts['CANCELLED'] ?? 0,
                ],
            ],
            'best_sellers' => $bestSellers,
        ]);
    }
}
