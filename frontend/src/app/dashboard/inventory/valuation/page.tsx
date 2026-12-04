"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import { apiRequest } from "@/lib/api";

type IngredientValuation = {
  id: number;
  name: string;
  unit: string;
  current_stock: string;
  average_unit_cost: string | null;
  inventory_value: string | null;
  cost_basis_known: boolean;
  is_active: boolean;
};

type ValuationData = {
  summary: {
    total_ingredients: number;
    valued_ingredients: number;
    unvalued_ingredients: number;
    valuation_completeness_percent: number;
    total_inventory_value: string;
  };
  ingredients: IngredientValuation[];
};

type ApiPayload = {
  message?: string;
  data?: ValuationData;
  errors?: Record<string, string[]>;
};

function formatRupiah(value: string | null): string {
  if (value === null) return "Belum dinilai";
  const match = /^(\d{1,13})(?:\.(\d{1,2}))?$/.exec(value);
  if (!match) return "Data biaya tidak valid";

  const whole = BigInt(match[1]).toLocaleString("id-ID");
  const fraction = (match[2] || "").padEnd(2, "0");
  return `Rp ${whole},${fraction}`;
}

function getErrorMessage(payload: ApiPayload, fallback: string): string {
  const firstError = payload.errors
    ? Object.values(payload.errors)[0]?.[0]
    : undefined;
  return firstError || payload.message || fallback;
}

export default function InventoryValuationPage() {
  const [data, setData] = useState<ValuationData | null>(null);
  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [accessDenied, setAccessDenied] = useState(false);
  const [editingIngredient, setEditingIngredient] = useState<IngredientValuation | null>(null);
  const [costInput, setCostInput] = useState("");
  const [costReason, setCostReason] = useState("");
  const [savingCost, setSavingCost] = useState(false);
  const [userName, setUserName] = useState("Owner");

  const loadValuation = useCallback(async (silent = false) => {
    if (silent) setRefreshing(true);
    else setLoading(true);
    setError("");

    try {
      const meResponse = await apiRequest("/me");
      if (meResponse.status === 401) {
        window.location.replace("/");
        return;
      }
      if (!meResponse.ok) {
        throw new Error("Sesi pengguna tidak dapat diverifikasi.");
      }

      const me = await meResponse.json();
      const user = me.user ?? me;
      if (user.role !== "owner") {
        setAccessDenied(true);
        setData(null);
        return;
      }

      setAccessDenied(false);
      setUserName(typeof user.name === "string" ? user.name : "Owner");

      const response = await apiRequest("/owner/inventory/valuation");
      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      const payload = (await response.json().catch(() => ({}))) as ApiPayload;
      if (response.status === 403) {
        setAccessDenied(true);
        setData(null);
        return;
      }
      if (!response.ok || !payload.data) {
        throw new Error(getErrorMessage(payload, "Gagal memuat valuasi persediaan."));
      }

      setData(payload.data);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Terjadi kesalahan saat memuat valuasi persediaan."
      );
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, []);

  useEffect(() => {
    void Promise.resolve().then(() => loadValuation());
  }, [loadValuation]);

  const saveCostBasis = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!editingIngredient || savingCost) return;

    if (!/^\\d{1,12}(?:\\.\\d{1,2})?$/.test(costInput.trim())) {
      setError("Masukkan biaya nonnegatif dengan maksimal dua angka desimal.");
      return;
    }
    if (costReason.trim().length < 5) {
      setError("Alasan rekonsiliasi minimal lima karakter.");
      return;
    }

    setSavingCost(true);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/inventory/${editingIngredient.id}/cost`, {
        method: "PATCH",
        body: JSON.stringify({
          average_unit_cost: costInput.trim(),
          reason: costReason.trim(),
        }),
      });
      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      const payload = (await response.json().catch(() => ({}))) as ApiPayload;
      if (!response.ok) {
        throw new Error(getErrorMessage(payload, "Cost basis gagal disimpan."));
      }

      setEditingIngredient(null);
      setCostInput("");
      setCostReason("");
      setSuccess("Cost basis berhasil diperbarui dan dicatat pada audit log.");
      await loadValuation(true);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Cost basis gagal disimpan.");
    } finally {
      setSavingCost(false);
    }
  };

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <aside className="fixed inset-y-0 left-0 hidden w-[250px] flex-col bg-[#302016] text-[#fff5e9] lg:flex">
        <div className="border-b border-white/10 px-6 py-7">
          <h1 className="text-lg font-black tracking-wide">LABOR_STATION</h1>
          <p className="mt-1 text-[10px] tracking-[0.2em] text-[#d8bfa5]">MANAGEMENT SYSTEM</p>
        </div>
        <nav aria-label="Navigasi utama" className="space-y-1 px-4 py-6">
          {[
            ["Dashboard", "/dashboard"],
            ["Transaksi", "/dashboard/transactions"],
            ["Produk", "/dashboard/products"],
            ["Resep Produk", "/dashboard/recipes"],
            ["Inventori", "/dashboard/inventory"],
            ["Valuasi Persediaan", "/dashboard/inventory/valuation"],
            ["Penerimaan Stok", "/dashboard/stock-receipts"],
            ["Purchase Order", "/dashboard/purchase-orders"],
            ["Stock Opname", "/dashboard/stock-opname"],
            ["Pemasok", "/dashboard/suppliers"],
            ["Pengeluaran", "/dashboard/expenses"],
            ["Laporan", "/dashboard/reports"],
            ["Audit Log", "/dashboard/activity"],
          ].map(([label, href]) => (
            <a
              key={href}
              href={href}
              aria-current={href === "/dashboard/inventory/valuation" ? "page" : undefined}
              className={`block rounded-xl px-4 py-3 text-sm transition ${
                href === "/dashboard/inventory/valuation"
                  ? "bg-[#e6c5a3] font-bold text-[#392619]"
                  : "text-[#ead9c7] hover:bg-white/10"
              }`}
            >
              {label}
            </a>
          ))}
        </nav>
        <div className="mt-auto border-t border-white/10 p-5">
          <p className="truncate text-sm font-bold">{userName}</p>
          <p className="mt-1 text-xs text-[#d8bfa5]">Owner Account</p>
          <button
            type="button"
            onClick={async () => {
              try {
                await apiRequest("/logout", { method: "POST" });
              } finally {
                window.location.replace("/");
              }
            }}
            className="mt-5 w-full rounded-xl px-4 py-3 text-left text-sm text-[#f2c6b8] hover:bg-red-500/10"
          >
            Sign Out
          </button>
        </div>
      </aside>

      <div className="lg:ml-[250px]">
        <header className="flex min-h-[76px] items-center justify-between gap-4 border-b border-[#e8d9ca] bg-[#fffaf4] px-5 py-4 sm:px-8">
          <div>
            <p className="text-xs text-[#92775f]">Workspace / Inventori / Owner</p>
            <h2 className="mt-1 text-lg font-extrabold">Valuasi Persediaan</h2>
          </div>
          <button
            type="button"
            onClick={() => void loadValuation(true)}
            disabled={loading || refreshing}
            className="rounded-xl border border-[#d9c6b4] bg-white px-4 py-2.5 text-sm font-bold text-[#69452d] transition hover:bg-[#f2e6d9] disabled:cursor-not-allowed disabled:opacity-50"
          >
            {refreshing ? "Memperbarui..." : "Perbarui data"}
          </button>
        </header>

        <div className="mx-auto max-w-[1500px] space-y-6 p-5 sm:p-8">
          <section className="overflow-hidden rounded-3xl bg-[#302016] p-6 text-[#fff5e9] shadow-lg sm:p-8">
            <div className="max-w-3xl">
              <p className="text-xs font-bold uppercase tracking-[0.22em] text-[#d8bfa5]">Inventory Intelligence</p>
              <h1 className="mt-3 text-2xl font-black sm:text-3xl">Nilai stok berdasarkan cost basis terverifikasi</h1>
              <p className="mt-3 max-w-2xl text-sm leading-6 text-[#ead9c7]">
                Nilai persediaan dihitung dari saldo stok dan rata-rata biaya per satuan.
                Stok pembukaan tanpa bukti biaya tetap ditandai belum dinilai, bukan diasumsikan gratis.
              </p>
            </div>
          </section>

          {error && (
            <div role="alert" className="rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">
              {error}
            </div>
          )}
          {success && (
            <div role="status" className="rounded-2xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">
              {success}
            </div>
          )}

          {accessDenied ? (
            <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center shadow-sm">
              <h2 className="text-xl font-black">Akses khusus Owner</h2>
              <p className="mx-auto mt-2 max-w-xl text-sm leading-6 text-[#80664e]">
                Data harga pokok dan nilai persediaan merupakan informasi keuangan yang hanya dapat diakses oleh Owner.
              </p>
              <a href="/dashboard" className="mt-5 inline-flex rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white">
                Kembali ke dashboard
              </a>
            </section>
          ) : loading ? (
            <section aria-live="polite" className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-10 text-center text-sm text-[#80664e]">
              Memuat data valuasi persediaan...
            </section>
          ) : data ? (
            <>
              <section className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <article className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <p className="text-xs font-bold uppercase tracking-wide text-[#92775f]">Total nilai persediaan</p>
                  <p className="mt-3 break-words text-2xl font-black text-[#543923]">{formatRupiah(data.summary.total_inventory_value)}</p>
                  <p className="mt-2 text-xs text-[#92775f]">Hanya bahan dengan cost basis terverifikasi</p>
                </article>
                <article className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <p className="text-xs font-bold uppercase tracking-wide text-[#92775f]">Bahan terdata</p>
                  <p className="mt-3 text-3xl font-black">{data.summary.total_ingredients}</p>
                  <p className="mt-2 text-xs text-[#92775f]">Termasuk bahan aktif dan nonaktif</p>
                </article>
                <article className="rounded-2xl border border-[#d6e4d6] bg-[#f4f8f2] p-5 shadow-sm">
                  <p className="text-xs font-bold uppercase tracking-wide text-[#54715a]">Cost basis tersedia</p>
                  <p className="mt-3 text-3xl font-black text-[#284c32]">{data.summary.valued_ingredients}</p>
                  <p className="mt-2 text-xs text-[#54715a]">Bahan dengan harga rata-rata tercatat</p>
                </article>
                <article className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <p className="text-xs font-bold uppercase tracking-wide text-[#92775f]">Kelengkapan valuasi</p>
                  <p className="mt-3 text-3xl font-black">{data.summary.valuation_completeness_percent.toLocaleString("id-ID")}%</p>
                  <div className="mt-3 h-2 overflow-hidden rounded-full bg-[#eadccf]">
                    <div
                      className="h-full rounded-full bg-[#9b795b]"
                      style={{ width: `${Math.min(100, Math.max(0, data.summary.valuation_completeness_percent))}%` }}
                    />
                  </div>
                  <p className="mt-2 text-xs text-[#92775f]">{data.summary.unvalued_ingredients} bahan belum dinilai</p>
                </article>
              </section>

              {data.summary.unvalued_ingredients > 0 && (
                <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                  <strong>Perlu rekonsiliasi:</strong> {data.summary.unvalued_ingredients} bahan belum memiliki cost basis.
                  Tetapkan harga pembukaan berdasarkan dokumen pembelian atau hasil rekonsiliasi sebelum menggunakan total valuasi sebagai angka laporan keuangan.
                </div>
              )}

              <section className="overflow-hidden rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                <div className="flex flex-col gap-2 border-b border-[#eadccf] px-5 py-5 sm:flex-row sm:items-end sm:justify-between sm:px-7">
                  <div>
                    <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Cost register</p>
                    <h2 className="mt-1 text-xl font-black">Rincian nilai bahan baku</h2>
                    <p className="mt-1 text-sm text-[#92775f]">Diurutkan berdasarkan nilai persediaan tertinggi</p>
                  </div>
                  <p className="text-xs text-[#92775f]">{data.ingredients.length} bahan</p>
                </div>
                <div className="overflow-x-auto">
                  <table className="w-full min-w-[780px] text-left text-sm">
                    <thead className="bg-[#f7efe6] text-xs uppercase tracking-wide text-[#80664e]">
                      <tr>
                        <th scope="col" className="px-5 py-4">Bahan baku</th>
                        <th scope="col" className="px-5 py-4 text-right">Saldo</th>
                        <th scope="col" className="px-5 py-4 text-right">Biaya rata-rata</th>
                        <th scope="col" className="px-5 py-4 text-right">Nilai persediaan</th>
                        <th scope="col" className="px-5 py-4">Status</th>
                        <th scope="col" className="px-5 py-4 text-right">Aksi</th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.ingredients.length === 0 ? (
                        <tr><td colSpan={6} className="px-5 py-12 text-center text-[#92775f]">Belum ada bahan baku.</td></tr>
                      ) : data.ingredients.map((ingredient) => (
                        <tr key={ingredient.id} className="border-t border-[#f0e5da]">
                          <td className="px-5 py-4">
                            <p className="font-bold">{ingredient.name}</p>
                            <p className="mt-1 text-xs text-[#92775f]">{ingredient.is_active ? "Aktif" : "Nonaktif"}</p>
                          </td>
                          <td className="px-5 py-4 text-right tabular-nums">{ingredient.current_stock} {ingredient.unit}</td>
                          <td className="px-5 py-4 text-right tabular-nums">{formatRupiah(ingredient.average_unit_cost)}</td>
                          <td className="px-5 py-4 text-right font-bold tabular-nums">{formatRupiah(ingredient.inventory_value)}</td>
                          <td className="px-5 py-4">
                            {ingredient.cost_basis_known ? (
                              <span className="rounded-full bg-[#e8f1e8] px-3 py-1.5 text-xs font-bold text-[#315b38]">Terverifikasi</span>
                            ) : (
                              <span className="rounded-full bg-amber-100 px-3 py-1.5 text-xs font-bold text-amber-900">Belum dinilai</span>
                            )}
                          </td>
                          <td className="px-5 py-4 text-right">
                            <button
                              type="button"
                              onClick={() => {
                                setError("");
                                setSuccess("");
                                setEditingIngredient(ingredient);
                                setCostInput(ingredient.average_unit_cost || "");
                                setCostReason("");
                              }}
                              className="rounded-lg border border-[#d9c6b4] px-3 py-2 text-xs font-bold text-[#69452d] transition hover:bg-[#f2e6d9]"
                            >
                              {ingredient.cost_basis_known ? "Rekonsiliasi" : "Tetapkan biaya"}
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </section>

              {editingIngredient && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-[#20150f]/60 p-4">
                  <section
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="cost-basis-title"
                    className="w-full max-w-xl rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-6 shadow-2xl"
                  >
                    <div className="flex items-start justify-between gap-4">
                      <div>
                        <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Owner control</p>
                        <h2 id="cost-basis-title" className="mt-1 text-xl font-black">Tetapkan cost basis</h2>
                        <p className="mt-1 text-sm text-[#92775f]">{editingIngredient.name} · per {editingIngredient.unit}</p>
                      </div>
                      <button
                        type="button"
                        onClick={() => setEditingIngredient(null)}
                        disabled={savingCost}
                        aria-label="Tutup formulir cost basis"
                        className="rounded-lg px-2 text-2xl text-[#92775f] disabled:opacity-40"
                      >
                        ×
                      </button>
                    </div>

                    <form onSubmit={saveCostBasis} className="mt-6 space-y-4">
                      <label className="block text-sm font-bold">
                        Biaya rata-rata per satuan (IDR)
                        <input
                          required
                          inputMode="decimal"
                          pattern="\\d+(\\.\\d{1,2})?"
                          maxLength={15}
                          value={costInput}
                          onChange={(event) => setCostInput(event.target.value)}
                          placeholder="Contoh: 12500.00"
                          className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 font-medium outline-none focus:border-[#9b795b]"
                        />
                      </label>
                      <label className="block text-sm font-bold">
                        Alasan penetapan atau rekonsiliasi
                        <textarea
                          required
                          minLength={5}
                          maxLength={1000}
                          rows={3}
                          value={costReason}
                          onChange={(event) => setCostReason(event.target.value)}
                          placeholder="Contoh: diverifikasi dari invoice pembelian tanggal ..."
                          className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 font-medium outline-none focus:border-[#9b795b]"
                        />
                      </label>
                      <p className="rounded-xl bg-[#f7efe6] p-3 text-xs leading-5 text-[#80664e]">
                        Perubahan hanya memperbarui dasar valuasi, tidak mengubah jumlah stok.
                        Nilai sebelum dan sesudah beserta alasan akan masuk ke audit log.
                      </p>
                      <div className="flex flex-col-reverse gap-2 sm:flex-row sm:justify-end">
                        <button
                          type="button"
                          onClick={() => setEditingIngredient(null)}
                          disabled={savingCost}
                          className="rounded-xl border border-[#d9c6b4] px-5 py-3 text-sm font-bold text-[#69452d] disabled:opacity-50"
                        >
                          Batal
                        </button>
                        <button
                          type="submit"
                          disabled={savingCost}
                          className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white transition hover:bg-[#543923] disabled:cursor-not-allowed disabled:opacity-50"
                        >
                          {savingCost ? "Menyimpan..." : "Simpan cost basis"}
                        </button>
                      </div>
                    </form>
                  </section>
                </div>
              )}
            </>
          ) : (
            <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center text-sm text-[#80664e]">
              Data valuasi belum tersedia. Coba perbarui data.
            </section>
          )}
        </div>
      </div>
    </main>
  );
}
