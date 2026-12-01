"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { apiRequest } from "@/lib/api";

type Period = "today" | "week" | "month";

type ReportData = {
  message: string;
  period: {
    filter: Period;
    start_date: string;
    end_date: string;
  };
  sales: {
    offline: number;
    grabfood: number;
    gross_total: number;
    net_total: number;
  };
  customer_payment_confirmations: {
    offline: number;
    grabfood_platform: number;
    total: number;
  };
  grabfood_payout: {
    total_transactions: number;
    platform_deduction: number;
    net_payout_received: number;
  };
  refunds: { total: number };
  expenses: { total: number };
  transactions: {
    total: number;
    unpaid: number;
    order_statuses: Record<string, number>;
  };
  best_sellers: Array<{
    product_name_snapshot: string;
    total_quantity: number;
    total_sales: number;
  }>;
};

const NAVIGATION = [
  { label: "Dashboard", href: "/dashboard" },
  { label: "Transaksi", href: "/dashboard/transactions" },
  { label: "Riwayat", href: "/dashboard/history" },
  { label: "Produk", href: "/dashboard/products" },
  { label: "Inventori", href: "/dashboard/inventory" },
  { label: "Pengeluaran", href: "/dashboard/expenses" },
  { label: "Laporan", href: "/dashboard/reports" },
  { label: "Audit Log", href: "/dashboard/activity" },
];

const ORDER_STATUS_LABELS: Record<string, string> = {
  NEW: "Pesanan baru",
  PREPARING: "Sedang disiapkan",
  READY: "Siap diambil",
  COMPLETED: "Selesai",
  CANCELLED: "Dibatalkan",
};

function formatRupiah(value: number | string): string {
  const amount = Number(value);
  return new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(Number.isFinite(amount) ? amount : 0);
}

function formatDate(value: string): string {
  if (!value) return "-";
  const date = new Date(value + "T00:00:00");
  if (Number.isNaN(date.getTime())) return value;

  return new Intl.DateTimeFormat("id-ID", {
    day: "2-digit",
    month: "long",
    year: "numeric",
  }).format(date);
}

async function readResponse(response: Response): Promise<unknown> {
  const result: unknown = await response.json().catch(() => ({}));
  const payload = result as { message?: string };

  if (!response.ok) {
    if (response.status === 401) {
      window.location.replace("/");
    }

    throw new Error(
      payload.message || `Permintaan gagal (${response.status}).`
    );
  }

  return result;
}

function csvCell(value: string | number): string {
  let text = String(value);

  // Numeric values are trusted numbers; only untrusted text needs formula
  // neutralization. Ignore leading control/whitespace characters because
  // spreadsheet applications may trim them before evaluating a cell.
  if (
    typeof value === "string" &&
    /^[\u0000-\u0020\uFEFF]*[=+\-@]/.test(text)
  ) {
    text = `'${text}`;
  }

  return `"${text.replaceAll('"', '""')}"`;
}

export default function ReportsPage() {
  const router = useRouter();

  const [isOwner, setIsOwner] = useState<boolean | null>(null);
  const [period, setPeriod] = useState<Period>("month");
  const [report, setReport] = useState<ReportData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    let active = true;

    async function verifyOwner() {
      try {
        const response = await apiRequest("/me");
        const result = await readResponse(response) as {
          user?: { role?: string };
          role?: string;
        };
        const role = result.user?.role ?? result.role ?? "";

        if (!active) return;

        if (role !== "owner") {
          setIsOwner(false);
          return;
        }

        setIsOwner(true);
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error ? err.message : "Gagal memverifikasi sesi."
          );
          setIsOwner(false);
        }
      }
    }

    void verifyOwner();

    return () => {
      active = false;
    };
  }, []);

  const loadReport = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const response = await apiRequest(
        `/owner/dashboard?period=${period}`
      );
      const result = await readResponse(response) as ReportData;
      setReport(result);
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : "Gagal mengambil ringkasan laporan."
      );
      setReport(null);
    } finally {
      setLoading(false);
    }
  }, [period]);

  useEffect(() => {
    if (isOwner !== true) return;

    let active = true;

    async function fetchReport() {
      try {
        const response = await apiRequest(
          `/owner/dashboard?period=${period}`
        );
        const result = await readResponse(response) as ReportData;

        if (!active) return;

        setError("");
        setReport(result);
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error
              ? err.message
              : "Gagal mengambil ringkasan laporan."
          );
          setReport(null);
        }
      } finally {
        if (active) setLoading(false);
      }
    }

    void fetchReport();

    return () => {
      active = false;
    };
  }, [isOwner, period]);

  const isReportCurrent = report?.period.filter === period;
  const isReportLoading = loading || (isOwner === true && !isReportCurrent);

  const orderStatusRows = useMemo(() => {
    const statuses = report?.transactions.order_statuses ?? {};

    return Object.entries(ORDER_STATUS_LABELS).map(([key, label]) => ({
      key,
      label,
      count: Number(statuses[key] || 0),
    }));
  }, [report]);

  const exportCsv = () => {
    if (!report) return;

    const rows: Array<Array<string | number>> = [
      ["LAPORAN LABOR_STATION"],
      ["Periode", report.period.filter],
      ["Tanggal mulai", report.period.start_date],
      ["Tanggal akhir", report.period.end_date],
      [],
      ["RINGKASAN PENJUALAN"],
      ["Penjualan Offline", report.sales.offline],
      ["Penjualan GrabFood", report.sales.grabfood],
      ["Penjualan Kotor", report.sales.gross_total],
      ["Refund Diproses", report.refunds.total],
      ["Penjualan Bersih Setelah Refund", report.sales.net_total],
      [],
      ["KONFIRMASI PEMBAYARAN"],
      ["Pembayaran Offline Terkonfirmasi", report.customer_payment_confirmations.offline],
      ["Pembayaran GrabFood Terkonfirmasi Platform", report.customer_payment_confirmations.grabfood_platform],
      ["Total Konfirmasi Pembayaran", report.customer_payment_confirmations.total],
      [],
      ["PENCAIRAN GRABFOOD"],
      ["Jumlah Transaksi Dicairkan", report.grabfood_payout.total_transactions],
      ["Potongan Platform", report.grabfood_payout.platform_deduction],
      ["Pencairan Bersih", report.grabfood_payout.net_payout_received],
      [],
      ["PENGELUARAN"],
      ["Total Pengeluaran", report.expenses.total],
      [],
      ["TRANSAKSI"],
      ["Jumlah Transaksi", report.transactions.total],
      ["Belum Dibayar", report.transactions.unpaid],
      ["STATUS PESANAN"],
      ...orderStatusRows.map((item) => [item.label, item.count]),
      [],
      ["PRODUK TERLARIS"],
      ["Nama Produk", "Kuantitas Terjual", "Nilai Penjualan"],
      ...report.best_sellers.map((item) => [
        item.product_name_snapshot,
        item.total_quantity,
        item.total_sales,
      ]),
    ];

    const csv = rows
      .map((row) => row.map((value) => csvCell(value)).join(","))
      .join("\r\n");

    const blob = new Blob(["\uFEFF", csv], {
      type: "text/csv;charset=utf-8;",
    });
    const url = window.URL.createObjectURL(blob);
    const anchor = document.createElement("a");
    anchor.href = url;
    anchor.download = `labor-station-report-${report.period.start_date}-${report.period.end_date}.csv`;
    document.body.appendChild(anchor);
    anchor.click();
    anchor.remove();
    window.URL.revokeObjectURL(url);
  };

  if (isOwner === false) {
    return (
      <main className="min-h-screen bg-[#f5eee6] p-6 text-[#392619]">
        <section className="mx-auto mt-16 max-w-lg rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center shadow-sm">
          <p className="text-3xl">▥</p>
          <h1 className="mt-4 text-2xl font-bold">Laporan khusus Owner</h1>
          <p className="mt-2 text-sm leading-6 text-[#92775f]">
            Ringkasan keuangan dan performa usaha hanya tersedia untuk akun Owner.
          </p>
          {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
          <button
            type="button"
            onClick={() => router.push("/dashboard")}
            className="mt-6 rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white"
          >
            Kembali ke Dashboard
          </button>
        </section>
      </main>
    );
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] p-4 text-[#392619] sm:p-6 lg:p-8">
      <div className="mx-auto max-w-7xl space-y-6">
        <header className="space-y-5">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.22em] text-[#a18468]">
                LABOR_STATION / BUSINESS INTELLIGENCE
              </p>
              <h1 className="mt-2 text-2xl font-black tracking-tight sm:text-3xl">
                Laporan Performa Usaha
              </h1>
              <p className="mt-1 text-sm text-[#92775f]">
                Ringkasan penjualan, pembayaran, pencairan, refund, dan biaya operasional.
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => router.push("/dashboard")}
                className="rounded-xl border border-[#ddc9b5] bg-[#fffaf4] px-4 py-3 text-sm font-semibold text-[#69452d] transition hover:bg-white"
              >
                ← Dashboard
              </button>
              <button
                type="button"
                onClick={exportCsv}
                disabled={!report || isReportLoading}
                className="rounded-xl bg-[#543923] px-4 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#69452d] disabled:cursor-not-allowed disabled:opacity-50"
              >
                ↓ Ekspor CSV
              </button>
            </div>
          </div>

          <nav className="flex gap-2 overflow-x-auto pb-1" aria-label="Navigasi dashboard">
            {NAVIGATION.map((item) => (
              <button
                key={item.href}
                type="button"
                onClick={() => router.push(item.href)}
                aria-current={item.href === "/dashboard/reports" ? "page" : undefined}
                className={`shrink-0 rounded-full px-4 py-2 text-xs font-bold transition ${
                  item.href === "/dashboard/reports"
                    ? "bg-[#543923] text-white"
                    : "border border-[#eadccf] bg-[#fffaf4] text-[#80664e] hover:bg-white"
                }`}
              >
                {item.label}
              </button>
            ))}
          </nav>
        </header>

        <section className="flex flex-wrap items-end justify-between gap-4 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-4 shadow-sm sm:p-5">
          <div>
            <p className="text-xs font-bold uppercase tracking-wider text-[#a18468]">Periode laporan</p>
            <h2 className="mt-1 font-bold">Pilih rentang ringkasan</h2>
            {report && (
              <p className="mt-1 text-xs text-[#92775f]">
                {formatDate(report.period.start_date)} – {formatDate(report.period.end_date)}
              </p>
            )}
          </div>
          <div className="flex w-full flex-col gap-2 sm:w-auto sm:flex-row">
            <select
              value={period}
              onChange={(event) => setPeriod(event.target.value as Period)}
              className="min-w-[180px] rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-semibold text-[#543923] outline-none focus:border-[#92704e]"
              aria-label="Periode laporan"
            >
              <option value="today">Hari ini</option>
              <option value="week">Minggu ini</option>
              <option value="month">Bulan ini</option>
            </select>
            <button
              type="button"
              onClick={() => void loadReport()}
              disabled={isReportLoading || isOwner !== true}
              className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-bold text-[#69452d] disabled:opacity-50"
            >
              {loading ? "Memuat..." : "↻ Perbarui"}
            </button>
          </div>
        </section>

        {error && (
          <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {error}
          </div>
        )}

        {isReportLoading ? (
          <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-12 text-center text-sm text-[#92775f]">
            Menyusun laporan dari data transaksi...
          </section>
        ) : report ? (
          <>
            <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <MetricCard
                title="Penjualan kotor"
                value={formatRupiah(report.sales.gross_total)}
                subtitle="Offline + GrabFood"
                icon="↗"
              />
              <MetricCard
                title="Setelah refund"
                value={formatRupiah(report.sales.net_total)}
                subtitle="Penjualan dikurangi refund"
                icon="◉"
              />
              <MetricCard
                title="Pengeluaran"
                value={formatRupiah(report.expenses.total)}
                subtitle="Berdasarkan tanggal pengeluaran"
                icon="↘"
              />
              <MetricCard
                title="Jumlah transaksi"
                value={report.transactions.total.toLocaleString("id-ID")}
                subtitle={`${report.transactions.unpaid.toLocaleString("id-ID")} belum dibayar`}
                icon="#"
              />
            </section>

            <section className="grid gap-4 lg:grid-cols-2">
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                <div className="flex items-center justify-between gap-3">
                  <div>
                    <h2 className="font-bold">Komposisi penjualan</h2>
                    <p className="mt-1 text-xs text-[#92775f]">Nilai transaksi berdasarkan channel</p>
                  </div>
                  <span className="rounded-full bg-[#efe1d2] px-3 py-1 text-xs font-bold text-[#69452d]">GROSS</span>
                </div>
                <div className="mt-6 space-y-5">
                  <BreakdownRow
                    label="Offline"
                    value={report.sales.offline}
                    total={report.sales.gross_total}
                  />
                  <BreakdownRow
                    label="GrabFood"
                    value={report.sales.grabfood}
                    total={report.sales.gross_total}
                  />
                </div>
                <div className="mt-6 border-t border-[#eadccf] pt-4">
                  <SummaryLine label="Total penjualan" value={formatRupiah(report.sales.gross_total)} strong />
                </div>
              </div>

              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                <h2 className="font-bold">Arus keuangan</h2>
                <p className="mt-1 text-xs text-[#92775f]">Konfirmasi pembayaran dan pencairan platform</p>
                <div className="mt-5 space-y-3">
                  <SummaryLine label="Pembayaran Offline" value={formatRupiah(report.customer_payment_confirmations.offline)} />
                  <SummaryLine label="Konfirmasi GrabFood" value={formatRupiah(report.customer_payment_confirmations.grabfood_platform)} />
                  <SummaryLine label="Refund diproses" value={formatRupiah(report.refunds.total)} />
                  <SummaryLine label="Pengeluaran" value={formatRupiah(report.expenses.total)} />
                  <div className="border-t border-[#eadccf] pt-3">
                    <SummaryLine label="Pencairan bersih GrabFood" value={formatRupiah(report.grabfood_payout.net_payout_received)} strong />
                    <p className="mt-1 text-[11px] text-[#a18b77]">
                      {report.grabfood_payout.total_transactions.toLocaleString("id-ID")} transaksi · Potongan {formatRupiah(report.grabfood_payout.platform_deduction)}
                    </p>
                  </div>
                </div>
              </div>
            </section>

            <section className="grid gap-4 lg:grid-cols-[1.1fr_0.9fr]">
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                <h2 className="font-bold">Produk terlaris</h2>
                <p className="mt-1 text-xs text-[#92775f]">Termasuk item katalog dan item manual</p>
                {report.best_sellers.length === 0 ? (
                  <p className="py-10 text-center text-sm text-[#a18b77]">Belum ada penjualan pada periode ini.</p>
                ) : (
                  <div className="mt-4 overflow-x-auto">
                    <table className="min-w-full text-left text-sm">
                      <thead className="text-[10px] uppercase tracking-wider text-[#92775f]">
                        <tr>
                          <th className="py-2 pr-3">Produk</th>
                          <th className="px-3 py-2 text-right">Qty</th>
                          <th className="py-2 pl-3 text-right">Penjualan</th>
                        </tr>
                      </thead>
                      <tbody className="divide-y divide-[#efe3d7]">
                        {report.best_sellers.map((item, index) => (
                          <tr key={`${item.product_name_snapshot}-${index}`}>
                            <td className="py-3 pr-3 font-semibold">{item.product_name_snapshot}</td>
                            <td className="px-3 py-3 text-right tabular-nums">{Number(item.total_quantity).toLocaleString("id-ID")}</td>
                            <td className="py-3 pl-3 text-right font-semibold tabular-nums">{formatRupiah(item.total_sales)}</td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}
              </div>

              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                <h2 className="font-bold">Status pesanan</h2>
                <p className="mt-1 text-xs text-[#92775f]">Distribusi transaksi yang dibuat pada periode ini</p>
                <div className="mt-4 space-y-4">
                  {orderStatusRows.map((item) => (
                    <BreakdownRow
                      key={item.key}
                      label={item.label}
                      value={item.count}
                      total={report.transactions.total}
                      numberFormat
                    />
                  ))}
                </div>
              </div>
            </section>

            <p className="text-[11px] leading-5 text-[#a18b77]">
              Catatan periode: penjualan dan jumlah transaksi mengikuti tanggal transaksi dibuat; pembayaran mengikuti agregat transaksi pada periode; refund mengikuti tanggal refund diproses; pengeluaran mengikuti tanggal pengeluaran; pencairan GrabFood mengikuti tanggal payout.
            </p>
          </>
        ) : (
          <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-12 text-center text-sm text-[#92775f]">
            Tidak ada laporan yang dapat ditampilkan.
          </section>
        )}
      </div>
    </main>
  );
}

function MetricCard({
  title,
  value,
  subtitle,
  icon,
}: {
  title: string;
  value: string;
  subtitle: string;
  icon: string;
}) {
  return (
    <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md">
      <div className="flex items-start justify-between gap-3">
        <div>
          <p className="text-sm font-medium text-[#92775f]">{title}</p>
          <p className="mt-3 text-xl font-black tracking-tight text-[#392619] sm:text-2xl">{value}</p>
          <p className="mt-2 text-xs text-[#a18b77]">{subtitle}</p>
        </div>
        <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-[#efe1d2] text-sm font-black text-[#69452d]">{icon}</span>
      </div>
    </div>
  );
}

function SummaryLine({
  label,
  value,
  strong = false,
}: {
  label: string;
  value: string;
  strong?: boolean;
}) {
  return (
    <div className={`flex items-center justify-between gap-4 ${strong ? "font-black text-[#392619]" : "text-sm text-[#80664e]"}`}>
      <span>{label}</span>
      <span className="text-right tabular-nums">{value}</span>
    </div>
  );
}

function BreakdownRow({
  label,
  value,
  total,
  numberFormat = false,
}: {
  label: string;
  value: number;
  total: number;
  numberFormat?: boolean;
}) {
  const numericValue = Number(value) || 0;
  const numericTotal = Number(total) || 0;
  const percentage = numericTotal > 0
    ? Math.min(100, Math.max(0, (numericValue / numericTotal) * 100))
    : 0;

  return (
    <div>
      <div className="mb-2 flex items-center justify-between gap-4 text-sm">
        <span className="font-semibold text-[#69452d]">{label}</span>
        <span className="font-bold tabular-nums text-[#392619]">
          {numberFormat ? numericValue.toLocaleString("id-ID") : formatRupiah(numericValue)}
        </span>
      </div>
      <div className="h-2 overflow-hidden rounded-full bg-[#efe3d7]">
        <div
          className="h-full rounded-full bg-[#8b684a] transition-[width]"
          style={{ width: `${percentage}%` }}
        />
      </div>
    </div>
  );
}
