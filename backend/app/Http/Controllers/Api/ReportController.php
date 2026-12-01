<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $isOwner = DB::transaction(function () use ($actorId): bool {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            return $actor->role?->slug === 'owner';
        });

        if (!$isOwner) {
            throw new AuthorizationException('Laporan hanya dapat diakses oleh Owner.');
        }

        $validated = $request->validate([
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => [
                'required',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],
        ]);

        $startDate = Carbon::createFromFormat('Y-m-d', $validated['date_from']);
        $endDate = Carbon::createFromFormat('Y-m-d', $validated['date_to']);

        if ($startDate->diffInDays($endDate) > 366) {
            throw ValidationException::withMessages([
                'date_to' => ['Rentang laporan maksimal 367 hari kalender.'],
            ]);
        }

        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->endOfDay();

        // Sales are attributed to transaction creation date; cancelled orders are excluded.
        $salesRows = Transaction::query()
            ->whereBetween('created_at', [$start, $end])
            ->where('order_status', '!=', 'CANCELLED')
            ->select(
                'sales_channel',
                DB::raw('COUNT(*) as transaction_count'),
                DB::raw('SUM(total) as gross_sales')
            )
            ->groupBy('sales_channel')
            ->get()
            ->keyBy('sales_channel');

        $sales = [];
        foreach (['OFFLINE', 'GRABFOOD'] as $channel) {
            $row = $salesRows->get($channel);
            $sales[$channel] = [
                'transaction_count' => (int) ($row->transaction_count ?? 0),
                'gross_sales' => (int) ($row->gross_sales ?? 0),
            ];
        }

        // Customer/platform payment confirmations are attributed to payments.paid_at.
        $paymentConfirmations = DB::table('payments')
            ->join('transactions', 'payments.transaction_id', '=', 'transactions.id')
            ->whereBetween('payments.paid_at', [$start, $end])
            ->where('transactions.order_status', '!=', 'CANCELLED')
            ->select(
                'transactions.sales_channel',
                'payments.method',
                DB::raw('COUNT(payments.id) as payment_count'),
                DB::raw('SUM(payments.amount) as total_amount')
            )
            ->groupBy('transactions.sales_channel', 'payments.method')
            ->orderBy('transactions.sales_channel')
            ->orderBy('payments.method')
            ->get()
            ->map(fn ($row) => [
                'sales_channel' => $row->sales_channel,
                'method' => $row->method,
                'payment_count' => (int) $row->payment_count,
                'total_amount' => (int) $row->total_amount,
            ])
            ->values();

        // Refunds are attributed to the actual refund timestamp, not the original sale date.
        $refunds = DB::table('refunds')
            ->join('transactions', 'refunds.transaction_id', '=', 'transactions.id')
            ->whereBetween('refunds.refunded_at', [$start, $end])
            ->select(
                'transactions.sales_channel',
                'refunds.method',
                DB::raw('COUNT(refunds.id) as refund_count'),
                DB::raw('SUM(refunds.amount) as total_amount')
            )
            ->groupBy('transactions.sales_channel', 'refunds.method')
            ->orderBy('transactions.sales_channel')
            ->orderBy('refunds.method')
            ->get()
            ->map(fn ($row) => [
                'sales_channel' => $row->sales_channel,
                'method' => $row->method,
                'refund_count' => (int) $row->refund_count,
                'total_amount' => (int) $row->total_amount,
            ])
            ->values();

        // GrabFood payout is attributed to payout_date and only paid-out records count.
        $payoutQuery = Transaction::query()
            ->where('sales_channel', 'GRABFOOD')
            ->where('payout_status', 'PAID_OUT')
            ->whereBetween('payout_date', [$start, $end]);

        $payout = [
            'transaction_count' => (int) (clone $payoutQuery)->count(),
            'platform_deduction' => (int) (clone $payoutQuery)->sum('platform_deduction'),
            'net_payout_received' => (int) (clone $payoutQuery)->sum('net_payout'),
        ];

        // Expenses are attributed to the manually recorded expense_date.
        $expenseQuery = Expense::query()
            ->whereDate('expense_date', '>=', $validated['date_from'])
            ->whereDate('expense_date', '<=', $validated['date_to']);

        $expenseTotal = (int) (clone $expenseQuery)->sum('amount');

        $expensesByCategory = DB::table('expenses')
            ->join(
                'expense_categories',
                'expenses.expense_category_id',
                '=',
                'expense_categories.id'
            )
            ->whereDate('expenses.expense_date', '>=', $validated['date_from'])
            ->whereDate('expenses.expense_date', '<=', $validated['date_to'])
            ->select(
                'expense_categories.id as category_id',
                'expense_categories.name as category_name',
                DB::raw('COUNT(expenses.id) as expense_count'),
                DB::raw('SUM(expenses.amount) as total_amount')
            )
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->orderByDesc('total_amount')
            ->get()
            ->map(fn ($row) => [
                'category_id' => (int) $row->category_id,
                'category_name' => $row->category_name,
                'expense_count' => (int) $row->expense_count,
                'total_amount' => (int) $row->total_amount,
            ])
            ->values();

        $orderStatuses = Transaction::query()
            ->whereBetween('created_at', [$start, $end])
            ->select('order_status', DB::raw('COUNT(*) as total'))
            ->groupBy('order_status')
            ->pluck('total', 'order_status')
            ->map(fn ($total) => (int) $total)
            ->all();

        $topProducts = DB::table('transaction_items')
            ->join(
                'transactions',
                'transaction_items.transaction_id',
                '=',
                'transactions.id'
            )
            ->whereBetween('transactions.created_at', [$start, $end])
            ->where('transactions.order_status', '!=', 'CANCELLED')
            ->select(
                'transaction_items.product_name_snapshot',
                DB::raw('SUM(transaction_items.quantity) as total_quantity'),
                DB::raw('SUM(transaction_items.subtotal) as total_sales')
            )
            ->groupBy('transaction_items.product_name_snapshot')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'product_name' => $row->product_name_snapshot,
                'total_quantity' => (int) $row->total_quantity,
                'total_sales' => (int) $row->total_sales,
            ])
            ->values();

        return response()->json([
            'message' => 'Laporan berhasil diambil.',
            'period' => [
                'date_from' => $validated['date_from'],
                'date_to' => $validated['date_to'],
                'maximum_days' => 367,
            ],
            'sales' => $sales,
            'payment_confirmations' => $paymentConfirmations,
            'refunds' => $refunds,
            'grabfood_payout' => $payout,
            'expenses' => [
                'total' => $expenseTotal,
                'by_category' => $expensesByCategory,
            ],
            'order_statuses' => $orderStatuses,
            'top_products' => $topProducts,
            'definitions' => [
                'sales' => 'Tanggal transaksi dibuat; pesanan CANCELLED tidak dihitung.',
                'payment_confirmations' => 'Tanggal pembayaran dikonfirmasi (payments.paid_at). Pembayaran GrabFood adalah konfirmasi platform, bukan pencairan ke rekening Owner.',
                'refunds' => 'Tanggal refund diproses (refunds.refunded_at).',
                'grabfood_payout' => 'Tanggal payout diterima (transactions.payout_date), hanya status PAID_OUT.',
                'expenses' => 'Tanggal pengeluaran yang dicatat (expenses.expense_date).',
                'profit' => 'Laba bersih tidak dihitung karena data harga pokok/COGS belum tersedia.',
            ],
        ]);
    }
}
