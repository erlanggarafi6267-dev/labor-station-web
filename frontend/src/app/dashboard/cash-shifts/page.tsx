"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type CashShift = {
  id: number;
  shift_number: string;
  status: "OPEN" | "CLOSED";
  cashier: { id: number; name: string } | null;
  opened_by: { id: number; name: string } | null;
  closed_by: { id: number; name: string } | null;
  opened_at: string;
  closed_at: string | null;
  opening_notes: string | null;
  closing_notes: string | null;
  opening_cash: string;
  cash_sales: string;
  cash_refunds: string;
  cash_in: string;
  cash_out: string;
  expected_cash: string;
  closing_cash: string | null;
  variance: string | null;
  movement_count: number;
  movements?: CashMovement[];
};

type CashMovement = {
  id: number;
  type: "IN" | "OUT";
  amount: string;
  reason: string;
  recorded_by: { id: number; name: string } | null;
  created_at: string;
};

type ApiResult<T> = {
  data?: T;
  message?: string;
  errors?: Record<string, string[]>;
};

type Paginated<T> = {
  data: T[];
  total: number;
  last_page: number;
};

const rupiah = (value: string | number | null | undefined) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(BigInt(String(value ?? "0")));

function getError(payload: ApiResult<unknown>, fallback: string) {
  return Object.values(payload.errors || {}).flat()[0] || payload.message || fallback;
}

export default function CashShiftsPage() {
  const [currentShift, setCurrentShift] = useState<CashShift | null>(null);
  const [history, setHistory] = useState<CashShift[]>([]);
  const [selectedShift, setSelectedShift] = useState<CashShift | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [openingCash, setOpeningCash] = useState("0");
  const [openIdempotencyKey, setOpenIdempotencyKey] = useState("");
  const [openingNotes, setOpeningNotes] = useState("");
  const [movementType, setMovementType] = useState<"IN" | "OUT">("IN");
  const [movementIdempotencyKey, setMovementIdempotencyKey] = useState("");
  const [movementAmount, setMovementAmount] = useState("");
  const [movementReason, setMovementReason] = useState("");
  const [closingCash, setClosingCash] = useState("");
  const [closingNotes, setClosingNotes] = useState("");

  const loadData = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const [currentResponse, historyResponse] = await Promise.all([
        apiRequest("/cash-shifts/current"),
        apiRequest("/cash-shifts?per_page=30"),
      ]);

      if (currentResponse.status === 401 || historyResponse.status === 401) {
        window.location.replace("/");
        return;
      }

      const currentPayload = (await currentResponse.json()) as ApiResult<CashShift | null>;
      const historyPayload = (await historyResponse.json()) as ApiResult<Paginated<CashShift>>;

      if (!currentResponse.ok || !historyResponse.ok) {
        throw new Error(getError(
          !currentResponse.ok ? currentPayload : historyPayload,
          "Gagal memuat data shift kasir."
        ));
      }

      setCurrentShift(currentPayload.data || null);
      setHistory(historyPayload.data?.data || []);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat data shift kasir.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let active = true;

    async function verifyAccess() {
      try {
        const response = await apiRequest("/me");
        if (response.status === 401 || !response.ok) {
          window.location.replace("/");
          return;
        }

        const payload = await response.json();
        const user = payload.user ?? payload;
        const permissions: string[] = user.permissions || [];
        const owner = user.role === "owner";
        const manage = owner || permissions.includes("cash_shift.manage");
        const view = owner || permissions.includes("cash_shift.view") || manage;

        if (!view) {
          if (active) {
            setError("Akun ini tidak memiliki izin melihat shift kasir.");
            setLoading(false);
          }
          return;
        }

        if (active) {
          setCanManage(manage);
          void loadData();
        }
      } catch {
        if (active) window.location.replace("/");
      }
    }

    void verifyAccess();
    return () => { active = false; };
  }, [loadData]);

  const openShift = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const requestKey = openIdempotencyKey || window.crypto.randomUUID();
      setOpenIdempotencyKey(requestKey);
      const response = await apiRequest("/cash-shifts/open", {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: requestKey,
          opening_cash: openingCash,
          opening_notes: openingNotes.trim() || null,
        }),
      });
      const payload = (await response.json()) as ApiResult<CashShift>;

      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal membuka shift kasir."));
      }

      setSuccess("Shift kasir berhasil dibuka. Pembayaran tunai sekarang dapat diproses.");
      setCurrentShift(payload.data);
      setOpenIdempotencyKey("");
      setOpeningCash("0");
      setOpeningNotes("");
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal membuka shift.");
    } finally {
      setSaving(false);
    }
  };

  const addMovement = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!currentShift) return;
    setBusy(true);
    setError("");
    setSuccess("");

    try {
      const requestKey = movementIdempotencyKey || window.crypto.randomUUID();
      setMovementIdempotencyKey(requestKey);
      const response = await apiRequest(`/cash-shifts/${currentShift.id}/movements`, {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: requestKey,
          type: movementType,
          amount: movementAmount,
          reason: movementReason.trim(),
        }),
      });
      const payload = (await response.json()) as ApiResult<CashMovement>;

      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal mencatat pergerakan kas."));
      }

      setSuccess(movementType === "IN" ? "Kas masuk berhasil dicatat." : "Kas keluar berhasil dicatat.");
      setMovementIdempotencyKey("");
      setMovementAmount("");
      setMovementReason("");
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal mencatat pergerakan kas.");
    } finally {
      setBusy(false);
    }
  };

  const closeShift = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!currentShift) return;

    if (!window.confirm(
      `Tutup ${currentShift.shift_number}? Pastikan uang fisik di laci sudah dihitung.`
    )) return;

    setBusy(true);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/cash-shifts/${currentShift.id}/close`, {
        method: "POST",
        body: JSON.stringify({
          closing_cash: closingCash,
          closing_notes: closingNotes.trim() || null,
        }),
      });
      const payload = (await response.json()) as ApiResult<CashShift>;

      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal menutup shift kasir."));
      }

      setSelectedShift(payload.data);
      setSuccess("Shift ditutup. Selisih kas sudah direkam untuk rekonsiliasi.");
      setClosingCash("");
      setClosingNotes("");
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal menutup shift.");
    } finally {
      setBusy(false);
    }
  };

  const openDetail = async (shift: CashShift) => {
    setError("");
    try {
      const response = await apiRequest(`/cash-shifts/${shift.id}`);
      const payload = (await response.json()) as ApiResult<CashShift>;
      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal memuat detail shift."));
      }
      setSelectedShift(payload.data);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail shift.");
    }
  };

  const variance = currentShift
    ? BigInt(closingCash || "0") - BigInt(currentShift.expected_cash)
    : BigInt(0);

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <header className="mb-7 flex flex-col gap-4 border-b border-[#e4d3c2] pb-6 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              LABOR_STATION · CASH CONTROL
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight sm:text-4xl">Shift Kasir & Kas Laci</h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Buka shift sebelum menerima pembayaran tunai. Saldo ekspektasi dihitung dari
              penjualan, refund, kas masuk, dan kas keluar yang tercatat di server.
            </p>
          </div>
          <nav className="flex flex-wrap gap-2 text-sm font-semibold">
            <Link href="/dashboard/transactions" className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]">POS</Link>
            <Link href="/dashboard" className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]">Dashboard</Link>
          </nav>
        </header>

        {error && <div role="alert" className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{error}</div>}
        {success && <div role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{success}</div>}

        {loading ? (
          <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center text-sm text-[#92775f]">Memuat shift kasir...</div>
        ) : currentShift ? (
          <div className="space-y-6">
            <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
              <div className="flex flex-wrap items-start justify-between gap-4">
                <div>
                  <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Active Drawer</p>
                  <h2 className="mt-1 text-2xl font-black">{currentShift.shift_number}</h2>
                  <p className="mt-1 text-xs text-[#92775f]">Dibuka {new Date(currentShift.opened_at).toLocaleString("id-ID")}</p>
                </div>
                <span className="rounded-full bg-emerald-100 px-3 py-1.5 text-xs font-bold text-emerald-800">OPEN</span>
              </div>

              <div className="mt-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {[
                  ["Modal awal", currentShift.opening_cash],
                  ["Penjualan tunai", currentShift.cash_sales],
                  ["Refund tunai", -currentShift.cash_refunds],
                  ["Kas masuk", currentShift.cash_in],
                  ["Kas keluar", -currentShift.cash_out],
                ].map(([label, value]) => (
                  <div key={String(label)} className="rounded-2xl border border-[#eadccf] bg-white p-4">
                    <p className="text-xs font-semibold text-[#92775f]">{label}</p>
                    <p className="mt-2 text-lg font-black tabular-nums">{rupiah(String(value))}</p>
                  </div>
                ))}
                <div className="rounded-2xl bg-[#69452d] p-4 text-white">
                  <p className="text-xs font-semibold text-white/75">Saldo kas ekspektasi</p>
                  <p className="mt-2 text-xl font-black tabular-nums">{rupiah(currentShift.expected_cash)}</p>
                </div>
              </div>
            </section>

            {canManage && (
              <div className="grid gap-6 xl:grid-cols-2">
                <form onSubmit={addMovement} className="space-y-4 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
                  <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Drawer Movement</p>
                    <h2 className="mt-1 text-xl font-black">Kas masuk / keluar</h2>
                    <p className="mt-1 text-xs text-[#92775f]">Catat setoran atau pengeluaran non-penjualan dengan alasan yang jelas.</p>
                  </div>
                  <div className="grid grid-cols-2 gap-2">
                    <button type="button" onClick={() => { setMovementIdempotencyKey(""); setMovementType("IN"); }} className={movementType === "IN" ? "rounded-xl bg-emerald-700 px-4 py-3 text-sm font-bold text-white" : "rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-bold text-[#69452d]"}>Kas Masuk</button>
                    <button type="button" onClick={() => { setMovementIdempotencyKey(""); setMovementType("OUT"); }} className={movementType === "OUT" ? "rounded-xl bg-red-700 px-4 py-3 text-sm font-bold text-white" : "rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-bold text-[#69452d]"}>Kas Keluar</button>
                  </div>
                  <label className="block text-sm font-semibold">
                    Nominal (Rp) *
                    <input type="number" required min="1" max="9223372036854775807" step="1" value={movementAmount} disabled={busy} onChange={(event) => { setMovementIdempotencyKey(""); setMovementAmount(event.target.value); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
                  </label>
                  <label className="block text-sm font-semibold">
                    Alasan *
                    <textarea required minLength={3} maxLength={500} rows={2} value={movementReason} disabled={busy} onChange={(event) => { setMovementIdempotencyKey(""); setMovementReason(event.target.value); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" placeholder="Contoh: uang kecil tambahan / pembelian kebutuhan kasir" />
                  </label>
                  <button type="submit" disabled={busy || !movementAmount || !movementReason.trim()} className="w-full rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923] disabled:opacity-50">{busy ? "Memproses..." : "Simpan Pergerakan Kas"}</button>
                </form>

                <form onSubmit={closeShift} className="space-y-4 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
                  <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Shift Reconciliation</p>
                    <h2 className="mt-1 text-xl font-black">Tutup & rekonsiliasi</h2>
                    <p className="mt-1 text-xs text-[#92775f]">Hitung uang fisik lalu masukkan total aktual. Selisih akan disimpan permanen.</p>
                  </div>
                  <div className="rounded-xl bg-[#f4e9dc] p-4">
                    <p className="text-xs font-semibold text-[#92775f]">Saldo ekspektasi server</p>
                    <p className="mt-1 text-2xl font-black">{rupiah(currentShift.expected_cash)}</p>
                  </div>
                  <label className="block text-sm font-semibold">
                    Uang fisik aktual (Rp) *
                    <input type="number" required min="0" max="9223372036854775807" step="1" value={closingCash} onChange={(event) => setClosingCash(event.target.value)} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
                  </label>
                  {closingCash !== "" && (
                    <p className={variance < BigInt(0) ? "text-sm font-bold text-red-700" : variance > BigInt(0) ? "text-sm font-bold text-emerald-700" : "text-sm font-bold text-[#69452d]"}>
                      Perkiraan selisih: {rupiah(variance.toString())}
                    </p>
                  )}
                  <label className="block text-sm font-semibold">
                    Catatan penutupan (opsional)
                    <textarea rows={2} maxLength={1000} value={closingNotes} onChange={(event) => setClosingNotes(event.target.value)} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
                  </label>
                  <button type="submit" disabled={busy || closingCash === ""} className="w-full rounded-xl bg-red-800 px-5 py-3 text-sm font-bold text-white hover:bg-red-900 disabled:opacity-50">{busy ? "Memproses..." : "Tutup Shift Kasir"}</button>
                </form>
              </div>
            )}
          </div>
        ) : (
          <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
            <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">No Active Shift</p>
            <h2 className="mt-1 text-2xl font-black">Belum ada shift kasir aktif</h2>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Pembayaran tunai dan refund tunai membutuhkan shift aktif agar setiap uang masuk dan keluar dapat direkonsiliasi.
            </p>
            {canManage ? (
              <form onSubmit={openShift} className="mt-6 grid gap-4 sm:max-w-xl">
                <label className="text-sm font-semibold">
                  Modal awal laci (Rp) *
                  <input type="number" required min="0" max="9223372036854775807" step="1" value={openingCash} disabled={saving} onChange={(event) => { setOpenIdempotencyKey(""); setOpeningCash(event.target.value); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
                </label>
                <label className="text-sm font-semibold">
                  Catatan pembukaan (opsional)
                  <textarea rows={2} maxLength={1000} value={openingNotes} disabled={saving} onChange={(event) => { setOpenIdempotencyKey(""); setOpeningNotes(event.target.value); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
                </label>
                <button type="submit" disabled={saving} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923] disabled:opacity-50">{saving ? "Membuka..." : "Buka Shift Kasir"}</button>
              </form>
            ) : (
              <p className="mt-5 text-sm font-semibold text-[#92775f]">Hubungi Owner untuk membuka shift kasir.</p>
            )}
          </section>
        )}

        <section className="mt-7 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Shift Archive</p>
              <h2 className="mt-1 text-xl font-black">Riwayat shift</h2>
              <p className="mt-1 text-xs text-[#92775f]">{history.length} shift terbaru</p>
            </div>
            <button type="button" onClick={() => void loadData()} disabled={loading} className="rounded-xl border border-[#ddc9b5] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f5eee6] disabled:opacity-50">Refresh</button>
          </div>
          <div className="mt-5 overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead>
                <tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                  <th className="px-3 py-3">Shift</th>
                  <th className="px-3 py-3">Kasir</th>
                  <th className="px-3 py-3">Dibuka</th>
                  <th className="px-3 py-3 text-right">Ekspektasi</th>
                  <th className="px-3 py-3 text-right">Selisih</th>
                  <th className="px-3 py-3">Status</th>
                  <th className="px-3 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-[#f0e5da]">
                {history.length === 0 ? (
                  <tr><td colSpan={7} className="px-3 py-10 text-center text-[#92775f]">Belum ada riwayat shift.</td></tr>
                ) : history.map((shift) => (
                  <tr key={shift.id}>
                    <td className="px-3 py-4 font-bold">{shift.shift_number}</td>
                    <td className="px-3 py-4">{shift.cashier?.name || "—"}</td>
                    <td className="px-3 py-4 text-xs text-[#92775f]">{new Date(shift.opened_at).toLocaleString("id-ID")}</td>
                    <td className="px-3 py-4 text-right tabular-nums">{rupiah(shift.expected_cash)}</td>
                    <td className={shift.variance === null ? "px-3 py-4 text-right text-[#92775f]" : BigInt(shift.variance) < BigInt(0) ? "px-3 py-4 text-right font-bold text-red-700" : BigInt(shift.variance) > BigInt(0) ? "px-3 py-4 text-right font-bold text-emerald-700" : "px-3 py-4 text-right font-bold text-[#69452d]"}>
                      {shift.variance === null ? "—" : rupiah(shift.variance)}
                    </td>
                    <td className="px-3 py-4">
                      <span className={shift.status === "OPEN" ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800" : "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"}>
                        {shift.status === "OPEN" ? "Open" : "Closed"}
                      </span>
                    </td>
                    <td className="px-3 py-4 text-right">
                      <button type="button" onClick={() => void openDetail(shift)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f5eee6]">Detail</button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </section>
      </div>

      {selectedShift && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setSelectedShift(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="cash-shift-detail-title" className="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-2xl sm:p-7">
            <div className="flex items-start justify-between gap-4">
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Cash Drawer Audit</p>
                <h2 id="cash-shift-detail-title" className="mt-1 text-xl font-black">{selectedShift.shift_number}</h2>
                <p className="mt-1 text-xs text-[#92775f]">{selectedShift.status} · {selectedShift.cashier?.name || "—"}</p>
              </div>
              <button type="button" onClick={() => setSelectedShift(null)} aria-label="Tutup detail shift" className="rounded-lg px-3 py-2 text-sm font-bold text-[#69452d] hover:bg-[#f1e4d7]">Tutup</button>
            </div>
            <div className="mt-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
              {[
                ["Modal awal", selectedShift.opening_cash],
                ["Penjualan tunai", selectedShift.cash_sales],
                ["Refund tunai", selectedShift.cash_refunds],
                ["Kas masuk", selectedShift.cash_in],
                ["Kas keluar", selectedShift.cash_out],
                ["Ekspektasi", selectedShift.expected_cash],
                ["Uang fisik", selectedShift.closing_cash],
                ["Selisih", selectedShift.variance],
              ].map(([label, value]) => (
                <div key={String(label)} className="rounded-xl border border-[#eadccf] bg-white p-3">
                  <p className="text-xs text-[#92775f]">{label}</p>
                  <p className="mt-1 font-black tabular-nums">{value === null ? "—" : rupiah(String(value))}</p>
                </div>
              ))}
            </div>
            <h3 className="mt-6 font-black">Pergerakan kas</h3>
            <div className="mt-3 overflow-x-auto rounded-xl border border-[#eadccf]">
              <table className="w-full min-w-[550px] text-left text-sm">
                <thead className="bg-[#f4e9dc] text-xs uppercase tracking-wide text-[#805f42]">
                  <tr><th className="px-3 py-3">Waktu</th><th className="px-3 py-3">Jenis</th><th className="px-3 py-3">Alasan</th><th className="px-3 py-3 text-right">Nominal</th><th className="px-3 py-3">Petugas</th></tr>
                </thead>
                <tbody className="divide-y divide-[#eadccf]">
                  {(selectedShift.movements || []).map((movement) => (
                    <tr key={movement.id}>
                      <td className="px-3 py-3 text-xs text-[#92775f]">{new Date(movement.created_at).toLocaleString("id-ID")}</td>
                      <td className={movement.type === "IN" ? "px-3 py-3 font-bold text-emerald-700" : "px-3 py-3 font-bold text-red-700"}>{movement.type === "IN" ? "Masuk" : "Keluar"}</td>
                      <td className="px-3 py-3">{movement.reason}</td>
                      <td className="px-3 py-3 text-right font-bold tabular-nums">{rupiah(movement.amount)}</td>
                      <td className="px-3 py-3 text-xs">{movement.recorded_by?.name || "—"}</td>
                    </tr>
                  ))}
                  {(selectedShift.movements || []).length === 0 && (
                    <tr><td colSpan={5} className="px-3 py-8 text-center text-[#92775f]">Belum ada pergerakan kas manual.</td></tr>
                  )}
                </tbody>
              </table>
            </div>
            {selectedShift.closing_notes && <p className="mt-4 rounded-xl bg-[#f4e9dc] p-3 text-sm text-[#80664e]">Catatan penutupan: {selectedShift.closing_notes}</p>}
          </section>
        </div>
      )}
    </main>
  );
}
