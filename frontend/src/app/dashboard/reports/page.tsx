"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type ReportUser = {
  id: number;
  name: string;
  email: string;
  role: string | null;
};

type ChannelSales = {
  transaction_count: number;
  gross_sales: number;
};

type BreakdownRow = {
  sales_channel: string;
  method: string;
  payment_count?: number;
  refund_count?: number;
  total_amount: number;
};

type ReportData = {
  period: { date_from: string; date_to: string; maximum_days: number };
  sales: { OFFLINE: ChannelSales; GRABFOOD: ChannelSales };
  payment_confirmations: BreakdownRow[];
  refunds: BreakdownRow[];
  grabfood_payout: {
    transaction_count: number;
    platform_deduction: number;
    net_payout_received: number;
  };
  expenses: {
    total: number;
    by_category: {
      category_id: number;
      category_name: string;
      expense_count: number;
      total_amount: number;
    }[];
  };
  order_statuses: Record<string, number>;
  top_products: {
    product_name: string;
    total_quantity: number;
    total_sales: number;
  }[];
  definitions: Record<string, string>;
};

type ApiPayload<T> = {
  message?: string;
  data?: T;
  user?: ReportUser;
  errors?: Record<string, string[]>;
};

type ReportApiResponse = ReportData & {
  message?: string;
  errors?: Record<string, string[]>;
};

const NAVIGATION = [
  { label: "Dashboard", href: "/dashboard", icon: "▦" },
  { label: "Transaksi", href: "/dashboard/transactions", icon: "▤" },
  { label: "Riwayat", href: "/dashboard/history", icon: "◷" },
  { label: "Produk", href: "/dashboard/products", icon: "◈" },
  { label: "Inventori", href: "/dashboard/inventory", icon: "▣" },
  { label: "Pengeluaran", href: "/dashboard/expenses", icon: "◉" },
  { label: "Laporan", href: "/dashboard/reports", icon: "▥" },
  { label: "Audit Log", href: "/dashboard/activity", icon: "⌁" },
];

function localDate(date: Date): string {
  const year = date.getFullYear();
  const month = String(date.getMonth() + 1).padStart(2, "0");
  const day = String(date.getDate()).padStart(2, "0");
  return `${year}-${month}-${day}`;
}

function rupiah(value: number): string {
  return new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value || 0);
}

function dateLabel(value: string): string {
  const date = new Date(`${value}T00:00:00`);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleDateString("id-ID", {
    day: "2-digit",
    month: "long",
    year: "numeric",
  });
}

function firstError(payload: ApiPayload<unknown>, fallback: string): string {
  const validation = payload.errors
    ? Object.values(payload.errors)[0]?.[0]
    : undefined;
  return validation || payload.message || fallback;
}

async function payload<T>(response: Response): Promise<T> {
  return response.json().catch(() => ({} as T));
}

function Metric({
  label,
  value,
  note,
  accent = false,
}: {
  label: string;
  value: string;
  note: string;
  accent?: boolean;
}) {
  return (
    <article className={`rounded-2xl border p-5 shadow-sm ${accent ? "border-[#543923] bg-[#543923] text-white" : "border-[#eadccf] bg-[#fffaf4] text-[#392619]"}`}>
      <p className={`text-xs font-semibold ${accent ? "text-[#e8d4bf]" : "text-[#92775f]"}`}>{label}</p>
      <p className="mt-3 break-words text-xl font-black tracking-tight sm:text-2xl">{value}</p>
      <p className={`mt-2 text-[11px] ${accent ? "text-[#e8d4bf]" : "text-[#a18b77]"}`}>{note}</p>
    </article>
  );
}

export default function ReportsPage() {
  const [user, setUser] = useState<ReportUser | null>(null);
  const [authChecking, setAuthChecking] = useState(true);
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [report, setReport] = useState<ReportData | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);

  useEffect(() => {
    queueMicrotask(() => {
      const currentDate = new Date();
      setDateFrom(localDate(new Date(currentDate.getFullYear(), currentDate.getMonth(), 1)));
      setDateTo(localDate(currentDate));
    });
  }, []);

  useEffect(() => {
    let active = true;

    async function verifyOwnerSession() {
      try {
        const response = await apiRequest("/me");
        const result = await payload<ApiPayload<unknown>>(response);

        if (!response.ok || !result.user?.id || result.user.role !== "owner") {
          window.location.replace("/");
          return;
        }

        if (active) setUser(result.user);
      } catch {
        if (active) window.location.replace("/");
      } finally {
        if (active) setAuthChecking(false);
      }
    }

    void verifyOwnerSession();

    return () => {
      active = false;
    };
  }, []);

  const loadReport = useCallback(async () => {
    if (!dateFrom || !dateTo) return;

    if (dateTo < dateFrom) {
      setError("Tanggal akhir tidak boleh lebih awal dari tanggal awal.");
      return;
    }

    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        date_from: dateFrom,
        date_to: dateTo,
      });
      const response = await apiRequest(`/owner/reports?${params.toString()}`);
      const result = await payload<ReportApiResponse>(response);

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      if (!response.ok || !result.sales || !result.expenses) {
        throw new Error(firstError(result, "Gagal memuat laporan."));
      }

      setReport(result);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Tidak dapat terhubung ke server.");
      setReport(null);
    } finally {
      setLoading(false);
    }
  }, [dateFrom, dateTo]);

  useEffect(() => {
    if (!user) return;
    queueMicrotask(() => {
      void loadReport();
    });
  }, [user, loadReport]);

  async function handleFilter(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    await loadReport();
  }

  async function handleLogout() {
    if (loggingOut) return;

    setLoggingOut(true);
    setError("");

    try {
      const response = await apiRequest("/logout", { method: "POST" });
      if (response.ok || response.status === 401) {
        window.location.replace("/");
        return;
      }

      const result = await payload<ApiPayload<unknown>>(response);
      setError(firstError(result, "Logout gagal. Sesi masih aktif."));
    } catch {
      setError("Tidak dapat menghubungi server. Sesi belum dipastikan berakhir.");
    } finally {
      setLoggingOut(false);
    }
  }

  if (authChecking) {
    return <main className="flex min-h-screen items-center justify-center bg-[#f7f0e8] text-sm font-semibold text-[#72543d]">Memverifikasi sesi Owner...</main>;
  }

  if (!user) return null;

  const totalSales = (report?.sales.OFFLINE.gross_sales ?? 0) + (report?.sales.GRABFOOD.gross_sales ?? 0);
  const totalTransactions = (report?.sales.OFFLINE.transaction_count ?? 0) + (report?.sales.GRABFOOD.transaction_count ?? 0);
  const totalRefunds = report?.refunds.reduce((sum, row) => sum + row.total_amount, 0) ?? 0;
  const totalPayments = report?.payment_confirmations.reduce((sum, row) => sum + row.total_amount, 0) ?? 0;

  return (
    <main className="min-h-screen bg-[#f7f0e8] text-[#392619]">
      <div className="mx-auto flex min-h-screen max-w-[1600px]">
        <aside className={`${sidebarOpen ? "fixed inset-y-0 left-0 z-40 flex" : "hidden"} w-64 shrink-0 flex-col border-r border-[#eadccf] bg-[#fffaf4] p-5 lg:sticky lg:top-0 lg:flex lg:h-screen`}>
          <div className="mb-8 flex items-center gap-3">
            <div className="flex h-11 w-11 items-center justify-center rounded-2xl bg-[#543923] text-xl text-[#f7e5d0]">L</div>
            <div>
              <p className="text-sm font-black tracking-wide">LABOR_STATION</p>
              <p className="text-[10px] font-semibold uppercase tracking-[0.18em] text-[#a17c5c]">Management</p>
            </div>
          </div>
          <nav aria-label="Navigasi utama" className="space-y-1">
            {NAVIGATION.map((item) => (
              <Link key={item.href} href={item.href} onClick={() => setSidebarOpen(false)} aria-current={item.href === "/dashboard/reports" ? "page" : undefined} className={`flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold transition ${item.href === "/dashboard/reports" ? "bg-[#543923] text-white shadow-sm" : "text-[#80664e] hover:bg-[#f3e8dc] hover:text-[#392619]"}`}>
                <span className="w-5 text-center text-base">{item.icon}</span>
                {item.label}
              </Link>
            ))}
          </nav>
          <div className="mt-auto rounded-2xl bg-[#f3e8dc] p-4">
            <p className="text-xs font-bold text-[#543923]">{user.name}</p>
            <p className="mt-1 truncate text-[11px] text-[#80664e]">{user.email}</p>
            <p className="mt-2 text-[10px] font-bold uppercase tracking-wider text-[#a17c5c]">Owner</p>
            <button type="button" onClick={() => void handleLogout()} disabled={loggingOut} className="mt-4 w-full rounded-xl border border-[#ddc9b5] px-3 py-2 text-left text-xs font-bold text-[#69452d] transition hover:bg-white disabled:opacity-50">{loggingOut ? "Keluar..." : "Keluar dari akun"}</button>
          </div>
        </aside>

        {sidebarOpen && <button type="button" aria-label="Tutup navigasi" onClick={() => setSidebarOpen(false)} className="fixed inset-0 z-30 bg-black/35 lg:hidden" />}

        <section className="min-w-0 flex-1 p-4 sm:p-6 lg:p-8">
          <header className="mb-7 flex items-center gap-3">
            <button type="button" onClick={() => setSidebarOpen(true)} aria-label="Buka navigasi" className="rounded-xl border border-[#ddc9b5] bg-[#fffaf4] px-3 py-2 text-lg lg:hidden">☰</button>
            <div>
              <p className="text-[10px] font-bold uppercase tracking-[0.24em] text-[#a17c5c]">Business intelligence</p>
              <h1 className="mt-1 text-2xl font-black tracking-tight sm:text-3xl">Laporan</h1>
              <p className="mt-1 text-xs text-[#92775f] sm:text-sm">Ringkasan aktivitas keuangan berdasarkan tanggal kejadian.</p>
            </div>
          </header>

          {error && <div role="alert" className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{error}</div>}

          <form onSubmit={handleFilter} className="mb-6 flex flex-col gap-3 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-4 shadow-sm sm:flex-row sm:items-end">
            <label className="flex-1 space-y-1 text-xs font-bold text-[#80664e]">
              Dari tanggal
              <input required type="date" value={dateFrom} onChange={(event) => setDateFrom(event.target.value)} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619]" />
            </label>
            <label className="flex-1 space-y-1 text-xs font-bold text-[#80664e]">
              Sampai tanggal
              <input required type="date" value={dateTo} onChange={(event) => setDateTo(event.target.value)} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619]" />
            </label>
            <button type="submit" disabled={loading} className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white shadow-sm hover:bg-[#3f291a] disabled:opacity-50">{loading ? "Memuat..." : "Tampilkan Laporan"}</button>
          </form>

          {loading && !report ? (
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-12 text-center text-sm text-[#92775f]">Menghitung laporan...</div>
          ) : report ? (
            <>
              <div className="mb-5 flex flex-wrap items-center justify-between gap-2">
                <p className="text-xs font-semibold text-[#80664e]">Periode {dateLabel(report.period.date_from)} — {dateLabel(report.period.date_to)}</p>
                <p className="text-[10px] text-[#a18b77]">Maksimal 367 hari kalender per permintaan</p>
              </div>

              <div className="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <Metric label="Nilai Transaksi" value={rupiah(totalSales)} note={`${totalTransactions} transaksi · pesanan batal dikecualikan`} accent />
                <Metric label="Konfirmasi Pembayaran" value={rupiah(totalPayments)} note="Dikelompokkan berdasarkan waktu pembayaran" />
                <Metric label="Total Pengeluaran" value={rupiah(report.expenses.total)} note="Berdasarkan tanggal pengeluaran" />
                <Metric label="Refund Diproses" value={rupiah(totalRefunds)} note="Berdasarkan waktu refund" />
                <Metric label="Payout GrabFood Diterima" value={rupiah(report.grabfood_payout.net_payout_received)} note={`${report.grabfood_payout.transaction_count} transaksi payout berhasil`} />
                <Metric label="Potongan Platform" value={rupiah(report.grabfood_payout.platform_deduction)} note="Payout GrabFood berstatus PAID_OUT" />
              </div>

              <div className="mb-6 grid gap-4 xl:grid-cols-2">
                <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <h2 className="font-black">Penjualan per Kanal</h2>
                  <p className="mt-1 text-xs text-[#92775f]">Dihitung dari tanggal transaksi dibuat.</p>
                  <div className="mt-5 space-y-4">
                    {(["OFFLINE", "GRABFOOD"] as const).map((channel) => (
                      <div key={channel}>
                        <div className="flex items-center justify-between gap-3 text-sm">
                          <span className="font-bold">{channel === "OFFLINE" ? "Offline" : "GrabFood"}</span>
                          <span className="font-black tabular-nums">{rupiah(report.sales[channel].gross_sales)}</span>
                        </div>
                        <div className="mt-2 h-2 overflow-hidden rounded-full bg-[#efe1d2]">
                          <div className="h-full rounded-full bg-[#8b674d]" style={{ width: `${totalSales > 0 ? (report.sales[channel].gross_sales / totalSales) * 100 : 0}%` }} />
                        </div>
                        <p className="mt-1 text-[11px] text-[#a18b77]">{report.sales[channel].transaction_count} transaksi</p>
                      </div>
                    ))}
                  </div>
                </section>

                <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <h2 className="font-black">Status Pesanan</h2>
                  <p className="mt-1 text-xs text-[#92775f]">Semua status termasuk pesanan batal.</p>
                  <div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">
                    {Object.entries(report.order_statuses).map(([status, count]) => (
                      <div key={status} className="rounded-xl bg-[#f5eee6] p-3">
                        <p className="text-[10px] font-bold uppercase tracking-wide text-[#92775f]">{status.replaceAll("_", " ")}</p>
                        <p className="mt-1 text-xl font-black">{count}</p>
                      </div>
                    ))}
                  </div>
                </section>
              </div>

              <div className="mb-6 grid gap-4 xl:grid-cols-2">
                <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                  <div className="border-b border-[#eadccf] p-5">
                    <h2 className="font-black">Pengeluaran per Kategori</h2>
                    <p className="mt-1 text-xs text-[#92775f]">Berdasarkan tanggal pengeluaran yang dicatat.</p>
                  </div>
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[420px] text-left text-sm">
                      <thead className="bg-[#f5eee6] text-[10px] uppercase tracking-wide text-[#80664e]"><tr><th className="px-5 py-3">Kategori</th><th className="px-5 py-3 text-right">Catatan</th><th className="px-5 py-3 text-right">Total</th></tr></thead>
                      <tbody className="divide-y divide-[#eee2d7]">
                        {report.expenses.by_category.length === 0 ? <tr><td colSpan={3} className="px-5 py-8 text-center text-xs text-[#92775f]">Tidak ada pengeluaran pada periode ini.</td></tr> : report.expenses.by_category.map((row) => <tr key={row.category_id}><td className="px-5 py-3 font-semibold">{row.category_name}</td><td className="px-5 py-3 text-right text-xs">{row.expense_count}</td><td className="px-5 py-3 text-right font-bold tabular-nums">{rupiah(row.total_amount)}</td></tr>)}
                      </tbody>
                    </table>
                  </div>
                </section>

                <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                  <div className="border-b border-[#eadccf] p-5">
                    <h2 className="font-black">Produk Teratas</h2>
                    <p className="mt-1 text-xs text-[#92775f]">Berdasarkan kuantitas item pada tanggal transaksi dibuat.</p>
                  </div>
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[420px] text-left text-sm">
                      <thead className="bg-[#f5eee6] text-[10px] uppercase tracking-wide text-[#80664e]"><tr><th className="px-5 py-3">Produk</th><th className="px-5 py-3 text-right">Qty</th><th className="px-5 py-3 text-right">Penjualan</th></tr></thead>
                      <tbody className="divide-y divide-[#eee2d7]">
                        {report.top_products.length === 0 ? <tr><td colSpan={3} className="px-5 py-8 text-center text-xs text-[#92775f]">Belum ada item terjual pada periode ini.</td></tr> : report.top_products.map((row, index) => <tr key={`${row.product_name}-${index}`}><td className="px-5 py-3 font-semibold">{row.product_name}</td><td className="px-5 py-3 text-right tabular-nums">{row.total_quantity}</td><td className="px-5 py-3 text-right font-bold tabular-nums">{rupiah(row.total_sales)}</td></tr>)}
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>

              <div className="mb-6 grid gap-4 xl:grid-cols-2">
                <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                  <div className="border-b border-[#eadccf] p-5"><h2 className="font-black">Konfirmasi Pembayaran</h2><p className="mt-1 text-xs text-[#92775f]">GrabFood merupakan konfirmasi platform, bukan payout ke rekening.</p></div>
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[380px] text-left text-sm">
                      <thead className="bg-[#f5eee6] text-[10px] uppercase tracking-wide text-[#80664e]"><tr><th className="px-5 py-3">Kanal</th><th className="px-5 py-3">Metode</th><th className="px-5 py-3 text-right">Jumlah</th><th className="px-5 py-3 text-right">Total</th></tr></thead>
                      <tbody className="divide-y divide-[#eee2d7]">
                        {report.payment_confirmations.length === 0 ? <tr><td colSpan={4} className="px-5 py-8 text-center text-xs text-[#92775f]">Tidak ada pembayaran dikonfirmasi.</td></tr> : report.payment_confirmations.map((row, index) => <tr key={`${row.sales_channel}-${row.method}-${index}`}><td className="px-5 py-3 text-xs font-bold">{row.sales_channel}</td><td className="px-5 py-3 text-xs">{row.method}</td><td className="px-5 py-3 text-right">{row.payment_count}</td><td className="px-5 py-3 text-right font-bold tabular-nums">{rupiah(row.total_amount)}</td></tr>)}
                      </tbody>
                    </table>
                  </div>
                </section>

                <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                  <div className="border-b border-[#eadccf] p-5"><h2 className="font-black">Refund Diproses</h2><p className="mt-1 text-xs text-[#92775f]">Dicatat pada tanggal refund dilakukan.</p></div>
                  <div className="overflow-x-auto">
                    <table className="w-full min-w-[380px] text-left text-sm">
                      <thead className="bg-[#f5eee6] text-[10px] uppercase tracking-wide text-[#80664e]"><tr><th className="px-5 py-3">Kanal</th><th className="px-5 py-3">Metode</th><th className="px-5 py-3 text-right">Jumlah</th><th className="px-5 py-3 text-right">Total</th></tr></thead>
                      <tbody className="divide-y divide-[#eee2d7]">
                        {report.refunds.length === 0 ? <tr><td colSpan={4} className="px-5 py-8 text-center text-xs text-[#92775f]">Tidak ada refund pada periode ini.</td></tr> : report.refunds.map((row, index) => <tr key={`${row.sales_channel}-${row.method}-${index}`}><td className="px-5 py-3 text-xs font-bold">{row.sales_channel}</td><td className="px-5 py-3 text-xs">{row.method}</td><td className="px-5 py-3 text-right">{row.refund_count}</td><td className="px-5 py-3 text-right font-bold tabular-nums">{rupiah(row.total_amount)}</td></tr>)}
                      </tbody>
                    </table>
                  </div>
                </section>
              </div>

              <section className="rounded-2xl border border-amber-200 bg-amber-50 p-5">
                <h2 className="text-sm font-black text-amber-950">Catatan interpretasi laporan</h2>
                <ul className="mt-3 space-y-2 text-xs leading-5 text-amber-900">
                  <li>• Penjualan memakai tanggal transaksi dibuat dan tidak menghitung pesanan CANCELLED.</li>
                  <li>• Pembayaran memakai waktu konfirmasi; dana GrabFood tetap dibedakan dari payout yang benar-benar diterima.</li>
                  <li>• Refund dan payout memakai tanggal proses masing-masing, sedangkan pengeluaran memakai tanggal yang dicatat.</li>
                  <li>• Laba bersih belum dihitung karena data harga pokok/COGS belum tersedia.</li>
                </ul>
              </section>
            </>
          ) : (
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-12 text-center text-sm text-[#92775f]">{loading ? "Memuat laporan..." : "Pilih rentang tanggal untuk menampilkan laporan."}</div>
          )}

          <footer className="mt-8 border-t border-[#e4d3c2] pt-5 text-center text-[11px] text-[#a18b77]">LABOR_STATION Management System · Reports</footer>
        </section>
      </div>
    </main>
  );
}
