"use client";

import { FormEvent, useCallback, useEffect, useRef, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type Shift = {
  id: number;
  status: "OPEN" | "CLOSED";
  opening_cash: number;
  opening_notes: string | null;
  opened_at: string;
  expected_cash: number;
  closing_cash: number | null;
  variance: number | null;
  closing_notes: string | null;
  closed_at: string | null;
  cashier: { id: number; name: string } | null;
  opened_by: { id: number; name: string } | null;
  closed_by: { id: number; name: string } | null;
};

type CashPayment = {
  id: number;
  invoice_number: string | null;
  amount: number;
  paid_at: string | null;
};

type CashMovement = {
  id: number;
  type: "IN" | "OUT";
  amount: number;
  reason: string;
  movement_at: string | null;
  recorded_by: { id: number; name: string } | null;
};

type ShiftDetail = Shift & {
  cash_payments: CashPayment[];
  cash_movements: CashMovement[];
};

type Paginated<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
};

type ApiResult<T> = {
  data?: T;
  message?: string;
  errors?: Record<string, string[]>;
};

const formatRupiah = (value: number) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(Number(value || 0));

const formatDate = (value: string | null) => {
  if (!value) return "-";
  return new Date(value).toLocaleString("id-ID", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
};

function getError(payload: ApiResult<unknown>, fallback: string) {
  const first = payload.errors ? Object.values(payload.errors).flat()[0] : null;
  return first || payload.message || fallback;
}

export default function CashierShiftsPage() {
  const [current, setCurrent] = useState<Shift | null>(null);
  const [canManage, setCanManage] = useState(false);
  const [history, setHistory] = useState<Paginated<Shift> | null>(null);
  const [detail, setDetail] = useState<ShiftDetail | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const [openingCash, setOpeningCash] = useState("");
  const [openingNotes, setOpeningNotes] = useState("");
  const [movementType, setMovementType] = useState<"IN" | "OUT">("IN");
  const [movementAmount, setMovementAmount] = useState("");
  const [movementReason, setMovementReason] = useState("");
  const movementKeyRef = useRef<string | null>(null);
  const [closingCash, setClosingCash] = useState("");
  const [closingNotes, setClosingNotes] = useState("");

  const loadData = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const [meResponse, currentResponse, historyResponse] = await Promise.all([
        apiRequest("/me"),
        apiRequest("/cashier-shifts/current"),
        apiRequest("/cashier-shifts?per_page=20"),
      ]);

      if (meResponse.status === 401 || currentResponse.status === 401 || historyResponse.status === 401) {
        window.location.replace("/");
        return;
      }

      const [mePayload, currentPayload, historyPayload] = await Promise.all([
        meResponse.json(),
        currentResponse.json() as Promise<ApiResult<Shift | null>>,
        historyResponse.json() as Promise<ApiResult<Paginated<Shift>>>,
      ]);

      if (!currentResponse.ok || !historyResponse.ok) {
        throw new Error(
          getError(
            !currentResponse.ok ? currentPayload : historyPayload,
            "Tidak dapat memuat data shift kasir."
          )
        );
      }

      const permissions = (mePayload as { user?: { permissions?: string[] } }).user?.permissions || [];
      setCanManage(permissions.includes("*") || permissions.includes("cashier_shift.manage"));
      setCurrent(currentPayload.data ?? null);
      setHistory(historyPayload.data ?? null);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Terjadi kesalahan saat memuat shift kasir."
      );
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    queueMicrotask(() => {
      void loadData();
    });
  }, [loadData]);

  const loadDetail = async (shiftId: number) => {
    setError("");
    try {
      const response = await apiRequest(`/cashier-shifts/${shiftId}`);
      const payload = (await response.json()) as ApiResult<ShiftDetail>;

      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal memuat detail shift."));
      }

      setDetail(payload.data);
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal memuat detail shift."
      );
    }
  };

  const submitOpen = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setNotice("");

    try {
      const response = await apiRequest("/cashier-shifts/open", {
        method: "POST",
        body: JSON.stringify({
          opening_cash: Number(openingCash),
          opening_notes: openingNotes.trim() || null,
        }),
      });
      const payload = (await response.json()) as ApiResult<Shift>;

      if (!response.ok) {
        throw new Error(getError(payload, "Gagal membuka shift kasir."));
      }

      setOpeningNotes("");
      setClosingCash("");
      setNotice("Shift kasir berhasil dibuka. Pembayaran tunai kini tercatat pada laci kas ini.");
      await loadData();
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal membuka shift kasir."
      );
    } finally {
      setSaving(false);
    }
  };

  const submitMovement = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!current) return;

    setSaving(true);
    setError("");
    setNotice("");

    try {
      const idempotencyKey = movementKeyRef.current || crypto.randomUUID();
      movementKeyRef.current = idempotencyKey;

      const response = await apiRequest(
        `/cashier-shifts/${current.id}/movements`,
        {
          method: "POST",
          body: JSON.stringify({
            type: movementType,
            amount: Number(movementAmount),
            reason: movementReason.trim(),
            idempotency_key: idempotencyKey,
          }),
        }
      );
      const payload = (await response.json()) as ApiResult<CashMovement>;

      if (!response.ok) {
        throw new Error(getError(payload, "Gagal mencatat pergerakan kas."));
      }

      setMovementAmount("");
      setMovementReason("");
      movementKeyRef.current = null;
      setNotice(
        movementType === "IN"
          ? "Kas masuk berhasil dicatat."
          : "Kas keluar berhasil dicatat."
      );
      await Promise.all([loadData(), loadDetail(current.id)]);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Gagal mencatat pergerakan kas."
      );
    } finally {
      setSaving(false);
    }
  };

  const submitClose = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!current) return;

    setSaving(true);
    setError("");
    setNotice("");

    try {
      const response = await apiRequest(
        `/cashier-shifts/${current.id}/close`,
        {
          method: "POST",
          body: JSON.stringify({
            closing_cash: Number(closingCash),
            closing_notes: closingNotes.trim() || null,
          }),
        }
      );
      const payload = (await response.json()) as ApiResult<Shift>;

      if (!response.ok) {
        throw new Error(getError(payload, "Gagal menutup shift kasir."));
      }

      setNotice(
        `Shift ditutup. Selisih kas: ${formatRupiah(payload.data?.variance ?? 0)}.`
      );
      setClosingNotes("");
      setDetail(null);
      await loadData();
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal menutup shift kasir."
      );
    } finally {
      setSaving(false);
    }
  };

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <header className="mb-7 flex flex-col gap-4 border-b border-[#e4d3c2] pb-6 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              LABOR_STATION · OPERASIONAL KAS
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight sm:text-4xl">
              Shift Kasir
            </h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Catat modal awal, penerimaan dan pengeluaran kas, lalu cocokkan
              saldo sistem dengan uang fisik saat pergantian shift.
            </p>
          </div>
          <nav className="flex flex-wrap gap-2 text-sm font-semibold">
            <Link
              href="/dashboard/transactions"
              className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]"
            >
              Transaksi
            </Link>
            <Link
              href="/dashboard"
              className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]"
            >
              Dashboard
            </Link>
          </nav>
        </header>

        {error && (
          <div role="alert" className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
            {error}
          </div>
        )}
        {notice && (
          <div role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {notice}
          </div>
        )}

        {loading ? (
          <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-12 text-center text-sm text-[#80664e]">
            Memuat data shift kasir...
          </div>
        ) : (
          <>
            {current ? (
              <section className="grid gap-5 xl:grid-cols-[1.15fr_0.85fr]">
                <div className="rounded-3xl border border-[#d8c4ad] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
                  <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                      <span className="inline-flex items-center rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">
                        SHIFT AKTIF
                      </span>
                      <h2 className="mt-3 text-2xl font-black">Laci kas sedang dibuka</h2>
                      <p className="mt-1 text-sm text-[#92775f]">
                        Dibuka {formatDate(current.opened_at)}
                      </p>
                    </div>
                    <button
                      type="button"
                      onClick={() => void loadDetail(current.id)}
                      className="rounded-xl border border-[#ddc9b5] px-4 py-2 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                    >
                      Lihat Buku Kas
                    </button>
                  </div>

                  <div className="mt-6 grid gap-3 sm:grid-cols-2">
                    <div className="rounded-2xl bg-[#f3e7da] p-4">
                      <p className="text-xs font-semibold uppercase tracking-wide text-[#80664e]">Modal Awal</p>
                      <p className="mt-2 text-2xl font-black">{formatRupiah(current.opening_cash)}</p>
                    </div>
                    <div className="rounded-2xl bg-[#e8f1e8] p-4">
                      <p className="text-xs font-semibold uppercase tracking-wide text-[#42634a]">Saldo Sistem Saat Ini</p>
                      <p className="mt-2 text-2xl font-black text-[#315b3a]">{formatRupiah(current.expected_cash)}</p>
                    </div>
                  </div>

                  {!canManage && (
                    <p className="mt-7 rounded-xl bg-[#f5eee6] p-4 text-sm text-[#80664e]">
                      Akun ini hanya memiliki akses baca untuk shift kasir.
                    </p>
                  )}
                  <form onSubmit={submitMovement} className="mt-7 border-t border-[#eadccf] pt-6">
                    <h3 className="text-lg font-extrabold">Pergerakan Kas</h3>
                    <p className="mt-1 text-sm text-[#92775f]">
                      Gunakan untuk kas kecil, setoran, atau penambahan uang laci.
                    </p>
                    <div className="mt-4 grid gap-3 sm:grid-cols-[150px_1fr]">
                      <label className="text-sm font-semibold">
                        Jenis
                        <select
                          value={movementType}
                          onChange={(event) => { movementKeyRef.current = null; setMovementType(event.target.value as "IN" | "OUT"); }}
                          className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                        >
                          <option value="IN">Kas Masuk</option>
                          <option value="OUT">Kas Keluar</option>
                        </select>
                      </label>
                      <label className="text-sm font-semibold">
                        Nominal (Rp)
                        <input
                          type="number"
                          min="1"
                          max="9223372036854775807"
                          step="1"
                          required
                          value={movementAmount}
                          onChange={(event) => { movementKeyRef.current = null; setMovementAmount(event.target.value); }}
                          className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                          placeholder="Contoh: 50000"
                        />
                      </label>
                    </div>
                    <label className="mt-3 block text-sm font-semibold">
                      Keterangan
                      <input
                        value={movementReason}
                        onChange={(event) => { movementKeyRef.current = null; setMovementReason(event.target.value); }}
                        minLength={3}
                        maxLength={500}
                        required
                        className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                        placeholder="Contoh: Setor kas ke Owner"
                      />
                    </label>
                    <button
                      type="submit"
                      disabled={saving || !canManage}
                      className="mt-4 w-full rounded-xl bg-[#69452d] px-5 py-3 font-bold text-white transition hover:bg-[#543923] disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto"
                    >
                      {saving ? "Menyimpan..." : "Catat Pergerakan Kas"}
                    </button>
                  </form>
                </div>

                <div className="rounded-3xl border border-[#d8c4ad] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
                  <h2 className="text-xl font-black">Tutup Shift</h2>
                  <p className="mt-2 text-sm leading-6 text-[#80664e]">
                    Hitung uang fisik di laci, masukkan hasil hitung, lalu sistem
                    menghitung selisih berdasarkan seluruh pembayaran tunai,
                    refund tunai, dan pergerakan kas.
                  </p>
                  <div className="mt-5 rounded-2xl border border-[#eadccf] bg-white p-4">
                    <p className="text-xs font-semibold uppercase tracking-wide text-[#92775f]">Saldo yang seharusnya</p>
                    <p className="mt-2 text-2xl font-black">{formatRupiah(current.expected_cash)}</p>
                  </div>
                  <form onSubmit={submitClose} className="mt-5">
                    <label className="block text-sm font-semibold">
                      Uang fisik hasil hitung (Rp)
                      <input
                        type="number"
                        min="0"
                        max="9223372036854775807"
                        step="1"
                        required
                        value={closingCash}
                        onChange={(event) => setClosingCash(event.target.value)}
                        className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                        placeholder="Masukkan hasil hitung kas"
                      />
                    </label>
                    <label className="mt-3 block text-sm font-semibold">
                      Catatan penutupan (opsional)
                      <textarea
                        value={closingNotes}
                        onChange={(event) => setClosingNotes(event.target.value)}
                        maxLength={1000}
                        rows={3}
                        className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                        placeholder="Catat alasan selisih bila ada"
                      />
                    </label>
                    <button
                      type="submit"
                      disabled={saving || closingCash === "" || !canManage}
                      className="mt-4 w-full rounded-xl bg-[#9a3f2f] px-5 py-3 font-bold text-white transition hover:bg-[#7d3226] disabled:cursor-not-allowed disabled:opacity-50"
                    >
                      {saving ? "Memproses..." : "Tutup Shift dan Rekonsiliasi"}
                    </button>
                  </form>
                </div>
              </section>
            ) : canManage ? (
              <section className="rounded-3xl border border-[#d8c4ad] bg-[#fffaf4] p-5 shadow-sm sm:p-8">
                <div className="max-w-2xl">
                  <span className="inline-flex rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">
                    BELUM ADA SHIFT AKTIF
                  </span>
                  <h2 className="mt-3 text-2xl font-black">Mulai operasional kasir</h2>
                  <p className="mt-2 text-sm leading-6 text-[#80664e]">
                    Masukkan jumlah uang fisik sebagai modal awal. Pembayaran
                    tunai tidak dapat diproses sebelum shift dibuka.
                  </p>
                  <form onSubmit={submitOpen} className="mt-6 grid gap-4 sm:grid-cols-2">
                    <label className="text-sm font-semibold">
                      Modal awal laci (Rp)
                      <input
                        type="number"
                        min="0"
                        max="9223372036854775807"
                        step="1"
                        required
                        value={openingCash}
                        onChange={(event) => setOpeningCash(event.target.value)}
                        className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                      />
                    </label>
                    <label className="text-sm font-semibold">
                      Catatan pembukaan (opsional)
                      <input
                        value={openingNotes}
                        onChange={(event) => setOpeningNotes(event.target.value)}
                        maxLength={500}
                        className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                        placeholder="Contoh: Modal awal shift pagi"
                      />
                    </label>
                    <div className="sm:col-span-2">
                      <button
                        type="submit"
                        disabled={saving || openingCash === "" || !canManage}
                        className="w-full rounded-xl bg-[#315b3a] px-5 py-3 font-bold text-white transition hover:bg-[#24482d] disabled:cursor-not-allowed disabled:opacity-50 sm:w-auto"
                      >
                        {saving ? "Membuka shift..." : "Buka Shift Kasir"}
                      </button>
                    </div>
                  </form>
                </div>
              </section>
            ) : (
              <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-6 text-sm text-[#80664e]">
                Belum ada shift aktif. Akun ini memiliki akses baca, tetapi tidak memiliki izin membuka shift.
              </section>
            )}

            <section className="mt-7 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
              <div className="flex flex-wrap items-end justify-between gap-3">
                <div>
                  <h2 className="text-xl font-black">Riwayat Shift</h2>
                  <p className="mt-1 text-sm text-[#92775f]">
                    Catatan pembukaan, penutupan, dan hasil rekonsiliasi.
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => void loadData()}
                  className="rounded-xl border border-[#ddc9b5] px-4 py-2 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                >
                  Muat Ulang
                </button>
              </div>

              <div className="mt-5 overflow-x-auto">
                <table className="w-full min-w-[720px] text-left text-sm">
                  <thead>
                    <tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                      <th className="px-3 py-3">Shift</th>
                      <th className="px-3 py-3">Kasir</th>
                      <th className="px-3 py-3 text-right">Modal Awal</th>
                      <th className="px-3 py-3 text-right">Saldo Sistem</th>
                      <th className="px-3 py-3">Status</th>
                      <th className="px-3 py-3"></th>
                    </tr>
                  </thead>
                  <tbody>
                    {(history?.data || []).length === 0 ? (
                      <tr>
                        <td colSpan={6} className="px-3 py-10 text-center text-[#92775f]">
                          Belum ada riwayat shift.
                        </td>
                      </tr>
                    ) : (
                      history?.data.map((shift) => (
                        <tr key={shift.id} className="border-b border-[#f0e5da] last:border-0">
                          <td className="px-3 py-4">
                            <p className="font-bold">#{shift.id}</p>
                            <p className="mt-1 text-xs text-[#92775f]">{formatDate(shift.opened_at)}</p>
                          </td>
                          <td className="px-3 py-4">{shift.cashier?.name || "-"}</td>
                          <td className="px-3 py-4 text-right font-semibold">{formatRupiah(shift.opening_cash)}</td>
                          <td className="px-3 py-4 text-right font-semibold">{formatRupiah(shift.expected_cash)}</td>
                          <td className="px-3 py-4">
                            <span className={shift.status === "OPEN"
                              ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800"
                              : "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"}>
                              {shift.status === "OPEN" ? "Aktif" : "Ditutup"}
                            </span>
                          </td>
                          <td className="px-3 py-4 text-right">
                            <button
                              type="button"
                              onClick={() => void loadDetail(shift.id)}
                              className="rounded-lg px-3 py-2 font-semibold text-[#69452d] hover:bg-[#f0e1d1]"
                            >
                              Detail
                            </button>
                          </td>
                        </tr>
                      ))
                    )}
                  </tbody>
                </table>
                <p className="mt-3 text-xs text-[#a18b77]">
                  Menampilkan {history?.data.length || 0} dari {history?.total || 0} shift terbaru.
                </p>
              </div>
            </section>

            {detail && (
              <section className="mt-7 rounded-3xl border border-[#d8c4ad] bg-white p-5 shadow-sm sm:p-7">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Buku Kas</p>
                    <h2 className="mt-1 text-xl font-black">Shift #{detail.id}</h2>
                    <p className="mt-1 text-sm text-[#92775f]">
                      {detail.cashier?.name} · {formatDate(detail.opened_at)}
                    </p>
                  </div>
                  <button
                    type="button"
                    onClick={() => setDetail(null)}
                    className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                  >
                    Tutup Detail
                  </button>
                </div>

                <div className="mt-5 grid gap-3 sm:grid-cols-3">
                  <div className="rounded-xl bg-[#f5eee6] p-4">
                    <p className="text-xs text-[#92775f]">Modal Awal</p>
                    <p className="mt-1 font-black">{formatRupiah(detail.opening_cash)}</p>
                  </div>
                  <div className="rounded-xl bg-[#edf5ed] p-4">
                    <p className="text-xs text-[#52775a]">Saldo Sistem</p>
                    <p className="mt-1 font-black">{formatRupiah(detail.expected_cash)}</p>
                  </div>
                  <div className="rounded-xl bg-[#f5eee6] p-4">
                    <p className="text-xs text-[#92775f]">Uang Fisik</p>
                    <p className="mt-1 font-black">{detail.closing_cash === null ? "Belum ditutup" : formatRupiah(detail.closing_cash)}</p>
                  </div>
                </div>

                <p className="mt-5 text-xs text-[#a18b77]">
                  Buku kas menampilkan maksimal 100 pembayaran tunai dan 100 pergerakan terbaru. Saldo rekonsiliasi tetap dihitung dari seluruh ledger shift.
                </p>
                <div className="mt-6 grid gap-6 lg:grid-cols-2">
                  <div>
                    <h3 className="font-extrabold">Pembayaran Tunai</h3>
                    <div className="mt-3 space-y-2">
                      {detail.cash_payments.length === 0 ? (
                        <p className="rounded-xl bg-[#f8f2eb] p-4 text-sm text-[#92775f]">Belum ada pembayaran tunai.</p>
                      ) : detail.cash_payments.map((payment) => (
                        <div key={payment.id} className="flex items-center justify-between gap-3 rounded-xl bg-[#f8f2eb] p-3">
                          <div>
                            <p className="text-sm font-bold">{payment.invoice_number || `Pembayaran #${payment.id}`}</p>
                            <p className="mt-1 text-xs text-[#92775f]">{formatDate(payment.paid_at)}</p>
                          </div>
                          <p className="text-sm font-bold text-emerald-800">+{formatRupiah(payment.amount)}</p>
                        </div>
                      ))}
                    </div>
                  </div>
                  <div>
                    <h3 className="font-extrabold">Pergerakan Kas</h3>
                    <div className="mt-3 space-y-2">
                      {detail.cash_movements.length === 0 ? (
                        <p className="rounded-xl bg-[#f8f2eb] p-4 text-sm text-[#92775f]">Belum ada pergerakan kas manual atau refund.</p>
                      ) : detail.cash_movements.map((movement) => (
                        <div key={movement.id} className="flex items-center justify-between gap-3 rounded-xl bg-[#f8f2eb] p-3">
                          <div className="min-w-0">
                            <p className="text-sm font-bold">{movement.reason}</p>
                            <p className="mt-1 text-xs text-[#92775f]">{movement.recorded_by?.name || "Pengguna"} · {formatDate(movement.movement_at)}</p>
                          </div>
                          <p className={movement.type === "IN" ? "shrink-0 text-sm font-bold text-emerald-800" : "shrink-0 text-sm font-bold text-red-700"}>
                            {movement.type === "IN" ? "+" : "-"}{formatRupiah(movement.amount)}
                          </p>
                        </div>
                      ))}
                    </div>
                  </div>
                </div>

                {detail.status === "CLOSED" && (
                  <div className="mt-6 rounded-xl border border-[#eadccf] bg-[#f8f2eb] p-4">
                    <p className="text-sm font-bold">Hasil Rekonsiliasi</p>
                    <p className="mt-2 text-sm">Selisih: <strong>{formatRupiah(detail.variance || 0)}</strong></p>
                    {detail.closing_notes && <p className="mt-1 text-sm text-[#80664e]">{detail.closing_notes}</p>}
                  </div>
                )}
              </section>
            )}
          </>
        )}

        <footer className="mt-8 border-t border-[#e4d3c2] pt-5 text-center text-xs text-[#a18b77]">
          LABOR_STATION · Cashier Shift & Cash Drawer
        </footer>
      </div>
    </main>
  );
}
