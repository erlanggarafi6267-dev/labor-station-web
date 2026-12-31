"use client";

import { useCallback, useEffect, useMemo, useState } from "react";

const API_URL = (process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api").replace(/\/$/, "");
type Period = "today" | "week" | "month";
type Dashboard = {
  message?: string;
  period: { filter: Period; start_date: string; end_date: string };
  sales: { offline: number; grabfood: number; gross_total: number };
  customer_payment_confirmations: { offline: number; grabfood_platform: number; total: number };
  grabfood_payout: { total_transactions: number; platform_deduction: number; net_payout_received: number };
  expenses: { total: number };
  transactions: { total: number; unpaid: number; order_statuses: Record<string, number> };
  best_sellers: { product_name_snapshot: string; total_quantity: number; total_sales: number }[];
};
type Result<T> = T & { user?: { role: string } };

function money(value: number) {
  return new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(value || 0);
}
function date(value: string) {
  return new Date(value + "T00:00:00").toLocaleDateString("id-ID", { day: "2-digit", month: "long", year: "numeric" });
}

export default function ReportsPage() {
  const [period, setPeriod] = useState<Period>("month");
  const [report, setReport] = useState<Dashboard | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [userName, setUserName] = useState("");
  const [ownerReady, setOwnerReady] = useState(false);

  const load = useCallback(async (signal?: AbortSignal) => {
    setLoading(true); setError("");
    try {
      const response = await fetch(API_URL + "/owner/dashboard?period=" + period, {
        credentials: "include", cache: "no-store", signal,
        headers: { Accept: "application/json" },
      });
      const result = await response.json().catch(() => ({})) as Dashboard;
      if (response.status === 401 || response.status === 403) {
        window.location.replace("/"); return;
      }
      if (!response.ok) throw new Error(result.message || "Gagal mengambil laporan.");
      setReport(result);
    } catch (err) {
      if (!(err instanceof Error && err.name === "AbortError")) {
        setError(err instanceof Error ? err.message : "Tidak dapat memuat laporan.");
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }, [period]);

  useEffect(() => {
    let active = true;
    fetch(API_URL + "/me", { credentials: "include", cache: "no-store", headers: { Accept: "application/json" } })
      .then(async (response) => {
        if (!response.ok) throw new Error("Sesi tidak valid.");
        return response.json() as Promise<{ user: { name: string; role: string } }>;
      })
      .then((result) => {
        if (!active) return;
        if (result.user?.role !== "owner") { window.location.replace("/"); return; }
        setUserName(result.user.name);
        setOwnerReady(true);
      })
      .catch(() => { if (active) window.location.replace("/"); });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    if (!ownerReady) return;
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) void load(controller.signal);
    });
    return () => controller.abort();
  }, [load, ownerReady]);

  const maxSales = Math.max(report?.sales.offline || 0, report?.sales.grabfood || 0, 1);
  const salesRows = useMemo(() => [
    { label: "Offline", value: report?.sales.offline || 0 },
    { label: "GrabFood", value: report?.sales.grabfood || 0 },
  ], [report]);

  function exportCsv() {
    if (!report) return;
    const rows = [
      ["LABOR_STATION - Ringkasan Laporan"],
      ["Periode", report.period.filter],
      ["Mulai", report.period.start_date],
      ["Selesai", report.period.end_date],
      [],
      ["Metrik", "Nilai (IDR / jumlah)"],
      ["Penjualan Offline", report.sales.offline],
      ["Penjualan GrabFood", report.sales.grabfood],
      ["Total Penjualan Bruto", report.sales.gross_total],
      ["Konfirmasi pembayaran Offline", report.customer_payment_confirmations.offline],
      ["Konfirmasi pembayaran platform GrabFood", report.customer_payment_confirmations.grabfood_platform],
      ["Pencairan GrabFood diterima", report.grabfood_payout.net_payout_received],
      ["Potongan platform GrabFood", report.grabfood_payout.platform_deduction],
      ["Total pengeluaran", report.expenses.total],
      ["Jumlah transaksi", report.transactions.total],
      ["Transaksi belum dibayar", report.transactions.unpaid],
      [],
      ["Produk", "Kuantitas", "Penjualan"],
      ...report.best_sellers.map((item) => [item.product_name_snapshot, item.total_quantity, item.total_sales]),
    ];
    const csv = rows.map((row) => row.map((cell) => {
      let value = String(cell ?? "");
      // Prevent spreadsheet formula injection from user-controlled labels.
      if (/^[\s]*[=+\-@]/.test(value)) value = "'" + value;
      return '"' + value.replace(/"/g, '""') + '"';
    }).join(",")).join("\r\n");
    const blob = new Blob(["\uFEFF" + csv], { type: "text/csv;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url; link.download = "labor-station-laporan-" + period + ".csv";
    document.body.appendChild(link); link.click(); link.remove(); URL.revokeObjectURL(url);
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <aside className="fixed inset-y-0 left-0 hidden w-[250px] flex-col bg-[#302016] text-[#fff5e9] lg:flex">
        <div className="border-b border-white/10 px-6 py-7"><h1 className="text-lg font-black">LABOR_STATION</h1><p className="mt-1 text-[10px] tracking-[0.2em] text-[#d8bfa5]">MANAGEMENT SYSTEM</p></div>
        <nav className="space-y-1 px-4 py-6">{[["Dashboard","/dashboard"],["Transaksi","/dashboard/transactions"],["Riwayat Transaksi","/dashboard/history"],["Produk","/dashboard/products"],["Inventori","/dashboard/inventory"],["Pengeluaran","/dashboard/expenses"],["Laporan","/dashboard/reports"],["Audit Log","/dashboard/activity"]].map(([label,href]) => <a key={href} href={href} aria-current={href === "/dashboard/reports" ? "page" : undefined} className={`block rounded-xl px-4 py-3 text-sm transition ${href === "/dashboard/reports" ? "bg-[#e6c5a3] font-bold text-[#392619]" : "text-[#ead9c7] hover:bg-white/10"}`}>{label}</a>)}</nav>
        <div className="mt-auto border-t border-white/10 p-5"><p className="truncate text-sm font-bold">{userName || "Owner"}</p><p className="mt-1 text-xs text-[#d8bfa5]">Owner Account</p></div>
      </aside>
      <section className="lg:ml-[250px]">
        <header className="flex flex-wrap items-center justify-between gap-3 border-b border-[#e8d9ca] bg-[#fffaf4] px-5 py-5 sm:px-8">
          <div><p className="text-xs uppercase tracking-[0.18em] text-[#92775f]">Analitik usaha</p><h2 className="mt-1 text-2xl font-black">Laporan & Ringkasan</h2><p className="mt-1 text-sm text-[#92775f]">Ringkasan transaksi, pembayaran, pencairan, dan pengeluaran.</p></div>
          <div className="flex flex-wrap gap-2"><select aria-label="Periode laporan" value={period} onChange={(e) => setPeriod(e.target.value as Period)} className="rounded-xl border border-[#d9c5b1] bg-white px-3 py-3 text-sm"><option value="today">Hari ini</option><option value="week">Minggu ini</option><option value="month">Bulan ini</option></select><button onClick={exportCsv} disabled={!report || loading} className="rounded-xl bg-[#543923] px-4 py-3 text-sm font-bold text-white disabled:opacity-40">Ekspor CSV</button></div>
        </header>
        <div className="space-y-5 p-5 sm:p-8">
          {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{error}</div>}
          {loading && <p className="text-sm text-[#92775f]">Memuat laporan...</p>}
          {report && <>
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs font-semibold uppercase tracking-wider text-[#92775f]">Rentang laporan</p><p className="mt-2 font-bold">{date(report.period.start_date)} – {date(report.period.end_date)}</p><p className="mt-1 text-xs text-[#92775f]">Sumber: ringkasan agregat API Owner. Penjualan menggunakan tanggal transaksi; pengeluaran menggunakan tanggal pengeluaran; pencairan menggunakan tanggal payout.</p></div>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Penjualan bruto</p><p className="mt-2 text-xl font-black">{money(report.sales.gross_total)}</p><p className="mt-1 text-xs text-[#92775f]">Transaksi non-cancelled</p></div>
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Pengeluaran</p><p className="mt-2 text-xl font-black">{money(report.expenses.total)}</p><p className="mt-1 text-xs text-[#92775f]">Berdasarkan tanggal biaya</p></div>
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Transaksi</p><p className="mt-2 text-xl font-black">{report.transactions.total}</p><p className="mt-1 text-xs text-[#92775f]">{report.transactions.unpaid} belum dibayar</p></div>
              <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Pencairan GrabFood</p><p className="mt-2 text-xl font-black">{money(report.grabfood_payout.net_payout_received)}</p><p className="mt-1 text-xs text-[#92775f]">{report.grabfood_payout.total_transactions} transaksi payout</p></div>
            </div>
            <div className="grid gap-5 xl:grid-cols-2">
              <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><h3 className="font-bold">Penjualan per kanal</h3><p className="mt-1 text-xs text-[#92775f]">Perbandingan nilai penjualan bruto.</p><div className="mt-6 space-y-5">{salesRows.map((item) => <div key={item.label}><div className="mb-2 flex justify-between text-sm"><span className="font-semibold">{item.label}</span><span>{money(item.value)}</span></div><div className="h-3 overflow-hidden rounded-full bg-[#eee2d5]"><div className="h-full rounded-full bg-[#8b6242]" style={{ width: ((item.value / maxSales) * 100) + "%" }} /></div></div>)}</div></section>
              <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><h3 className="font-bold">Konfirmasi & pencairan</h3><div className="mt-4 space-y-3 text-sm"><div className="flex justify-between border-b border-[#eee1d4] pb-3"><span className="text-[#775b43]">Konfirmasi Offline</span><strong>{money(report.customer_payment_confirmations.offline)}</strong></div><div className="flex justify-between border-b border-[#eee1d4] pb-3"><span className="text-[#775b43]">Konfirmasi platform GrabFood</span><strong>{money(report.customer_payment_confirmations.grabfood_platform)}</strong></div><div className="flex justify-between border-b border-[#eee1d4] pb-3"><span className="text-[#775b43]">Potongan platform</span><strong>{money(report.grabfood_payout.platform_deduction)}</strong></div><div className="flex justify-between"><span className="text-[#775b43]">Payout bersih diterima</span><strong>{money(report.grabfood_payout.net_payout_received)}</strong></div></div></section>
            </div>
            <div className="grid gap-5 xl:grid-cols-2">
              <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><h3 className="font-bold">Status pesanan</h3><div className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3">{Object.entries(report.transactions.order_statuses).map(([key,value]) => <div key={key} className="rounded-xl bg-[#f5eee6] p-4"><p className="text-xs text-[#92775f]">{key.replace("_"," ")}</p><p className="mt-1 text-xl font-black">{value}</p></div>)}</div></section>
              <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><h3 className="font-bold">Produk terlaris</h3>{report.best_sellers.length ? <div className="mt-3 divide-y divide-[#eee1d4]">{report.best_sellers.map((item,index) => <div key={item.product_name_snapshot + index} className="flex items-center justify-between gap-3 py-3"><div className="min-w-0"><p className="truncate text-sm font-bold">{index+1}. {item.product_name_snapshot}</p><p className="mt-1 text-xs text-[#92775f]">{item.total_quantity} terjual</p></div><strong className="whitespace-nowrap text-sm">{money(item.total_sales)}</strong></div>)}</div> : <p className="mt-4 text-sm text-[#92775f]">Belum ada data produk terjual pada periode ini.</p>}</section>
            </div>
            <p className="text-xs leading-relaxed text-[#92775f]">Catatan: penjualan bruto dikurangi pengeluaran bukan laba bersih akuntansi. Angka ini belum memperhitungkan HPP, pajak, depresiasi, dan biaya lain yang tidak tercatat pada modul pengeluaran.</p>
          </>}
        </div>
      </section>
    </main>
  );
}
