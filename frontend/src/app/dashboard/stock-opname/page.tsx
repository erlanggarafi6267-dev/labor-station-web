"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type Ingredient = {
  id: number;
  name: string;
  unit: string;
  current_stock: string | number;
  minimum_stock: string | number;
  is_active: boolean;
};

type OpnameItem = {
  id: number;
  ingredient_id: number;
  ingredient_name: string;
  unit: string;
  system_quantity: string;
  counted_quantity: string;
  difference_quantity: string;
  stock_movement: {
    id: number;
    type: string;
    stock_before: string;
    stock_after: string;
  } | null;
};

type Opname = {
  id: number;
  opname_number: string;
  status: "DRAFT" | "FINALIZED" | "CANCELLED";
  notes: string | null;
  counted_at: string;
  finalized_at: string | null;
  cancelled_at: string | null;
  created_by: { id: number; name: string } | null;
  items_count: number;
  adjusted_count: number | null;
  items?: OpnameItem[];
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
  current_page: number;
};

type DraftItem = {
  ingredient_id: number;
  counted_quantity: string;
};

const formatQuantity = (value: string | number) =>
  new Intl.NumberFormat("id-ID", { maximumFractionDigits: 3 }).format(Number(value) || 0);

const localDateTimeValue = (date: Date) => {
  const adjusted = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return adjusted.toISOString().slice(0, 16);
};

function getError(payload: ApiResult<unknown>, fallback: string) {
  return Object.values(payload.errors || {}).flat()[0] || payload.message || fallback;
}

function statusLabel(status: Opname["status"]) {
  if (status === "FINALIZED") return "Final";
  if (status === "CANCELLED") return "Dibatalkan";
  return "Draft";
}

export default function StockOpnamePage() {
  const [ingredients, setIngredients] = useState<Ingredient[]>([]);
  const [opnames, setOpnames] = useState<Opname[]>([]);
  const [selectedOpname, setSelectedOpname] = useState<Opname | null>(null);
  const [draftItems, setDraftItems] = useState<DraftItem[]>([]);
  const [selectedIngredientId, setSelectedIngredientId] = useState("");
  const [countedQuantity, setCountedQuantity] = useState("");
  const [ingredientSearch, setIngredientSearch] = useState("");
  const [notes, setNotes] = useState("");
  const [countedAt, setCountedAt] = useState("");
  const [idempotencyKey, setIdempotencyKey] = useState("");
  const [statusFilter, setStatusFilter] = useState<"ALL" | Opname["status"]>("ALL");
  const [canManage, setCanManage] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const loadData = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const [opnameResponse, ingredientFirstResponse] = await Promise.all([
        apiRequest("/inventory/opnames?per_page=50"),
        apiRequest("/inventory?status=active&per_page=100&page=1"),
      ]);

      if (opnameResponse.status === 401 || ingredientFirstResponse.status === 401) {
        window.location.replace("/");
        return;
      }

      const opnamePayload = (await opnameResponse.json()) as ApiResult<Paginated<Opname>>;
      const ingredientPayload = (await ingredientFirstResponse.json()) as ApiResult<{
        data: Paginated<Ingredient>;
        summary: unknown;
      }>;

      if (!opnameResponse.ok || !opnamePayload.data) {
        throw new Error(getError(opnamePayload, "Gagal memuat riwayat stock opname."));
      }
      if (!ingredientFirstResponse.ok || !ingredientPayload.data) {
        throw new Error(getError(ingredientPayload, "Gagal memuat daftar bahan baku."));
      }

      const firstPage = ingredientPayload.data.data;
      const ingredientPages = [firstPage.data || []];

      if (firstPage.last_page > 1) {
        const remaining = await Promise.all(
          Array.from({ length: firstPage.last_page - 1 }, (_, index) =>
            apiRequest(`/inventory?status=active&per_page=100&page=${index + 2}`)
          )
        );

        for (const response of remaining) {
          if (!response.ok) {
            throw new Error("Gagal memuat seluruh halaman bahan baku.");
          }
          const payload = (await response.json()) as ApiResult<{
            data: Paginated<Ingredient>;
            summary: unknown;
          }>;
          if (!payload.data?.data) {
            throw new Error("Respons daftar bahan baku tidak valid.");
          }
          ingredientPages.push(payload.data.data.data || []);
        }
      }

      setIngredients(ingredientPages.flat());
      setOpnames(opnamePayload.data.data || []);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat stock opname.");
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
        const manage = owner || permissions.includes("inventory.stock.manage");
        const canView = owner || permissions.includes("inventory.view") || manage;

        if (!canView) {
          if (active) {
            setError("Akun ini tidak memiliki izin melihat inventaris dan stock opname.");
            setLoading(false);
          }
          return;
        }

        if (active) {
          setCanManage(manage);
          setCountedAt(localDateTimeValue(new Date()));
          void loadData();
        }
      } catch {
        if (active) window.location.replace("/");
      }
    }

    void verifyAccess();
    return () => { active = false; };
  }, [loadData]);

  const filteredIngredients = useMemo(() => {
    const search = ingredientSearch.trim().toLocaleLowerCase("id-ID");
    return ingredients.filter((ingredient) =>
      !draftItems.some((item) => item.ingredient_id === ingredient.id)
      && (!search || ingredient.name.toLocaleLowerCase("id-ID").includes(search))
    );
  }, [ingredients, draftItems, ingredientSearch]);

  const addDraftItem = () => {
    const ingredientId = Number(selectedIngredientId);
    const ingredient = ingredients.find((item) => item.id === ingredientId);
    if (!ingredient || draftItems.some((item) => item.ingredient_id === ingredientId)) return;

    setDraftItems((current) => [
      ...current,
      {
        ingredient_id: ingredientId,
        counted_quantity: String(ingredient.current_stock),
      },
    ]);
    setSelectedIngredientId("");
    setCountedQuantity("");
    setIngredientSearch("");
    setIdempotencyKey(window.crypto.randomUUID());
  };

  const updateDraftItem = (ingredientId: number, value: string) => {
    setDraftItems((current) => current.map((item) =>
      item.ingredient_id === ingredientId
        ? { ...item, counted_quantity: value }
        : item
    ));
    setIdempotencyKey(window.crypto.randomUUID());
  };

  const removeDraftItem = (ingredientId: number) => {
    setDraftItems((current) => current.filter((item) => item.ingredient_id !== ingredientId));
    setIdempotencyKey(window.crypto.randomUUID());
  };

  const updateNotes = (value: string) => {
    setNotes(value);
    setIdempotencyKey(window.crypto.randomUUID());
  };

  const updateCountedAt = (value: string) => {
    setCountedAt(value);
    setIdempotencyKey(window.crypto.randomUUID());
  };

  const createOpname = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (draftItems.length === 0) {
      setError("Tambahkan minimal satu bahan baku untuk dihitung.");
      return;
    }

    setSaving(true);
    setError("");
    setSuccess("");
    const requestKey = idempotencyKey || window.crypto.randomUUID();
    setIdempotencyKey(requestKey);

    try {
      const response = await apiRequest("/inventory/opnames", {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: requestKey,
          counted_at: new Date(countedAt).toISOString(),
          notes: notes.trim() || null,
          items: draftItems.map((item) => ({
            ingredient_id: item.ingredient_id,
            counted_quantity: item.counted_quantity,
          })),
        }),
      });
      const payload = (await response.json()) as ApiResult<Opname>;

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }
      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal membuat draft stock opname."));
      }

      setSuccess("Draft stock opname dibuat. Saldo stok belum berubah sampai draft difinalisasi.");
      setDraftItems([]);
      setNotes("");
      setIdempotencyKey("");
      setCountedAt(localDateTimeValue(new Date()));
      setSelectedOpname(payload.data);
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal membuat stock opname.");
    } finally {
      setSaving(false);
    }
  };

  const openDetail = async (opname: Opname) => {
    setError("");
    try {
      const response = await apiRequest(`/inventory/opnames/${opname.id}`);
      const payload = (await response.json()) as ApiResult<Opname>;
      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal memuat detail stock opname."));
      }
      setSelectedOpname(payload.data);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail.");
    }
  };

  const finalizeOpname = async (opname: Opname) => {
    if (!window.confirm(
      `Finalisasi ${opname.opname_number}? Selisih akan langsung diterapkan ke saldo stok dan tidak dapat dibatalkan.`
    )) return;

    setBusyId(opname.id);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/inventory/opnames/${opname.id}/finalize`, {
        method: "POST",
      });
      const payload = (await response.json()) as ApiResult<Opname>;
      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal memfinalisasi stock opname."));
      }

      setSuccess("Stock opname difinalisasi. Selisih stok telah dicatat sebagai adjustment.");
      setSelectedOpname(payload.data);
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memfinalisasi stock opname.");
    } finally {
      setBusyId(null);
    }
  };

  const cancelOpname = async (opname: Opname) => {
    if (!window.confirm(`Batalkan draft ${opname.opname_number}? Saldo stok tidak akan berubah.`)) return;

    setBusyId(opname.id);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/inventory/opnames/${opname.id}/cancel`, {
        method: "PATCH",
      });
      const payload = (await response.json()) as ApiResult<Opname>;
      if (!response.ok || !payload.data) {
        throw new Error(getError(payload, "Gagal membatalkan draft stock opname."));
      }

      setSuccess("Draft stock opname dibatalkan.");
      setSelectedOpname(payload.data);
      await loadData();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal membatalkan draft.");
    } finally {
      setBusyId(null);
    }
  };

  const filteredOpnames = opnames.filter((opname) =>
    statusFilter === "ALL" || opname.status === statusFilter
  );

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <header className="mb-7 flex flex-col gap-4 border-b border-[#e4d3c2] pb-6 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              LABOR_STATION · INVENTORY CONTROL
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight sm:text-4xl">
              Stock Opname
            </h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Catat hasil hitung fisik, tinjau selisih, lalu finalisasi dalam satu proses
              atomik. Draft tidak mengubah saldo stok.
            </p>
          </div>
          <nav className="flex flex-wrap gap-2 text-sm font-semibold">
            <Link href="/dashboard/inventory" className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]">
              Inventaris
            </Link>
            <Link href="/dashboard/stock-receipts" className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]">
              Penerimaan Stok
            </Link>
            <Link href="/dashboard" className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]">
              Dashboard
            </Link>
          </nav>
        </header>

        {error && <div role="alert" className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{error}</div>}
        {success && <div role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{success}</div>}

        <div className="grid gap-6 xl:grid-cols-[minmax(0,1.1fr)_minmax(360px,0.9fr)]">
          {canManage && (
            <form onSubmit={createOpname} className="space-y-5 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Physical Count</p>
                <h2 className="mt-1 text-xl font-black">Buat draft hitung stok</h2>
                <p className="mt-1 text-xs text-[#92775f]">Pilih bahan yang dihitung. Saldo sistem akan disimpan sebagai snapshot.</p>
              </div>

              <div className="grid gap-3 sm:grid-cols-2">
                <label className="text-sm font-semibold">
                  Tanggal hitung *
                  <input
                    type="datetime-local"
                    required
                    value={countedAt}
                    onChange={(event) => updateCountedAt(event.target.value)}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Cari bahan
                  <input
                    value={ingredientSearch}
                    onChange={(event) => setIngredientSearch(event.target.value)}
                    placeholder="Nama bahan baku"
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
              </div>

              <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_150px_auto]">
                <label className="text-sm font-semibold">
                  Bahan baku
                  <select
                    value={selectedIngredientId}
                    onChange={(event) => {
                      const id = event.target.value;
                      setSelectedIngredientId(id);
                      const ingredient = ingredients.find((item) => String(item.id) === id);
                      setCountedQuantity(ingredient ? String(ingredient.current_stock) : "");
                    }}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  >
                    <option value="">Pilih bahan</option>
                    {filteredIngredients.map((ingredient) => (
                      <option key={ingredient.id} value={ingredient.id}>
                        {ingredient.name} · sistem {formatQuantity(ingredient.current_stock)} {ingredient.unit}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="text-sm font-semibold">
                  Hasil hitung
                  <input
                    inputMode="decimal"
                    pattern="[0-9]+([.][0-9]{1,3})?"
                    value={countedQuantity}
                    onChange={(event) => setCountedQuantity(event.target.value)}
                    placeholder="0.000"
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                <button
                  type="button"
                  onClick={() => {
                    if (!selectedIngredientId) return;
                    setDraftItems((current) => [
                      ...current,
                      { ingredient_id: Number(selectedIngredientId), counted_quantity: countedQuantity },
                    ]);
                    setSelectedIngredientId("");
                    setCountedQuantity("");
                  }}
                  disabled={!selectedIngredientId || !/^[0-9]+([.][0-9]{1,3})?$/.test(countedQuantity)}
                  className="self-end rounded-xl bg-[#69452d] px-4 py-3 text-sm font-bold text-white hover:bg-[#543923] disabled:opacity-40"
                >
                  Tambah
                </button>
              </div>

              <div className="space-y-3">
                <div className="flex items-center justify-between">
                  <h3 className="font-extrabold">Daftar hasil hitung</h3>
                  <span className="text-xs text-[#92775f]">{draftItems.length} bahan dipilih</span>
                </div>
                {draftItems.length === 0 ? (
                  <div className="rounded-xl border border-dashed border-[#ddc9b5] p-6 text-center text-sm text-[#92775f]">
                    Belum ada bahan. Pilih bahan baku lalu masukkan hasil hitung fisiknya.
                  </div>
                ) : draftItems.map((item) => {
                  const ingredient = ingredients.find((entry) => entry.id === item.ingredient_id);
                  const system = Number(ingredient?.current_stock || 0);
                  const counted = Number(item.counted_quantity || 0);
                  const difference = counted - system;
                  return (
                    <div key={item.ingredient_id} className="grid gap-3 rounded-xl border border-[#eadccf] bg-white p-4 sm:grid-cols-[minmax(0,1fr)_130px_120px_auto] sm:items-center">
                      <div>
                        <p className="font-bold">{ingredient?.name || "Bahan tidak ditemukan"}</p>
                        <p className="mt-1 text-xs text-[#92775f]">Sistem {formatQuantity(system)} {ingredient?.unit}</p>
                      </div>
                      <label className="text-xs font-semibold text-[#92775f]">
                        Fisik
                        <input
                          inputMode="decimal"
                          pattern="[0-9]+([.][0-9]{1,3})?"
                          value={item.counted_quantity}
                          onChange={(event) => updateDraftItem(item.ingredient_id, event.target.value)}
                          className="mt-1 w-full rounded-lg border border-[#ddc9b5] px-2 py-2 text-sm text-[#392619]"
                        />
                      </label>
                      <div>
                        <p className="text-xs text-[#92775f]">Selisih</p>
                        <p className={difference < 0 ? "mt-1 font-black text-red-700" : difference > 0 ? "mt-1 font-black text-emerald-700" : "mt-1 font-black text-[#69452d]"}>
                          {difference > 0 ? "+" : ""}{formatQuantity(difference)}
                        </p>
                      </div>
                      <button type="button" onClick={() => removeDraftItem(item.ingredient_id)} className="rounded-lg px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50">
                        Hapus
                      </button>
                    </div>
                  );
                })}
              </div>

              <label className="block text-sm font-semibold">
                Catatan (opsional)
                <textarea
                  rows={2}
                  maxLength={2000}
                  value={notes}
                  onChange={(event) => updateNotes(event.target.value)}
                  placeholder="Contoh: hitung fisik setelah tutup operasional"
                  className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                />
              </label>

              <button
                type="submit"
                disabled={saving || draftItems.length === 0 || draftItems.some((item) => !/^[0-9]+([.][0-9]{1,3})?$/.test(item.counted_quantity))}
                className="w-full rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white hover:bg-[#69452d] disabled:opacity-50"
              >
                {saving ? "Menyimpan..." : "Simpan draft stock opname"}
              </button>
            </form>
          )}

          <section className="space-y-4 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
            <div className="flex flex-wrap items-end justify-between gap-3">
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Reconciliation History</p>
                <h2 className="mt-1 text-xl font-black">Riwayat stock opname</h2>
                <p className="mt-1 text-xs text-[#92775f]">{opnames.length} dokumen terbaru</p>
              </div>
              <select
                value={statusFilter}
                onChange={(event) => setStatusFilter(event.target.value as typeof statusFilter)}
                className="rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm"
                aria-label="Filter status stock opname"
              >
                <option value="ALL">Semua status</option>
                <option value="DRAFT">Draft</option>
                <option value="FINALIZED">Final</option>
                <option value="CANCELLED">Dibatalkan</option>
              </select>
            </div>

            {loading ? (
              <p className="rounded-xl bg-[#f7f0e8] p-4 text-sm text-[#92775f]">Memuat riwayat...</p>
            ) : filteredOpnames.length === 0 ? (
              <div className="rounded-xl border border-dashed border-[#ddc9b5] p-6 text-center text-sm text-[#92775f]">
                Belum ada dokumen stock opname untuk filter ini.
              </div>
            ) : filteredOpnames.map((opname) => (
              <article key={opname.id} className="rounded-xl border border-[#eadccf] bg-white p-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <p className="font-black text-[#543923]">{opname.opname_number}</p>
                    <p className="mt-1 text-xs text-[#92775f]">{new Date(opname.counted_at).toLocaleString("id-ID")}</p>
                  </div>
                  <span className={
                    opname.status === "FINALIZED"
                      ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800"
                      : opname.status === "CANCELLED"
                        ? "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"
                        : "rounded-full bg-amber-100 px-2.5 py-1 text-xs font-bold text-amber-800"
                  }>
                    {statusLabel(opname.status)}
                  </span>
                </div>
                <div className="mt-3 flex flex-wrap justify-between gap-2 text-xs text-[#92775f]">
                  <span>{opname.items_count} bahan · {opname.adjusted_count ?? "—"} adjustment</span>
                  <span>{opname.created_by?.name || "—"}</span>
                </div>
                <div className="mt-3 flex flex-wrap gap-2">
                  <button type="button" onClick={() => void openDetail(opname)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f5eee6]">
                    Detail
                  </button>
                  {canManage && opname.status === "DRAFT" && (
                    <>
                      <button
                        type="button"
                        onClick={() => void finalizeOpname(opname)}
                        disabled={busyId === opname.id}
                        className="rounded-lg bg-[#69452d] px-3 py-2 text-xs font-bold text-white hover:bg-[#543923] disabled:opacity-50"
                      >
                        {busyId === opname.id ? "Memproses..." : "Finalisasi"}
                      </button>
                      <button
                        type="button"
                        onClick={() => void cancelOpname(opname)}
                        disabled={busyId === opname.id}
                        className="rounded-lg border border-red-200 px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                      >
                        Batalkan
                      </button>
                    </>
                  )}
                </div>
              </article>
            ))}
            <button type="button" onClick={() => void loadData()} disabled={loading} className="w-full rounded-xl border border-[#ddc9b5] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f5eee6] disabled:opacity-50">
              Refresh data
            </button>
          </section>
        </div>
      </div>

      {selectedOpname && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setSelectedOpname(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="opname-detail-title" className="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-2xl sm:p-7">
            <div className="flex items-start justify-between gap-4">
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Stock Opname Record</p>
                <h2 id="opname-detail-title" className="mt-1 text-xl font-black">{selectedOpname.opname_number}</h2>
                <p className="mt-1 text-xs text-[#92775f]">{statusLabel(selectedOpname.status)} · {new Date(selectedOpname.counted_at).toLocaleString("id-ID")}</p>
              </div>
              <button type="button" onClick={() => setSelectedOpname(null)} aria-label="Tutup detail" className="rounded-lg px-3 py-2 text-sm font-bold text-[#69452d] hover:bg-[#f1e4d7]">
                Tutup
              </button>
            </div>

            {selectedOpname.notes && <p className="mt-4 rounded-xl bg-[#f4e9dc] p-3 text-sm text-[#80664e]">{selectedOpname.notes}</p>}

            <div className="mt-5 overflow-x-auto rounded-xl border border-[#eadccf]">
              <table className="w-full min-w-[650px] text-left text-sm">
                <thead className="bg-[#f4e9dc] text-xs uppercase tracking-wide text-[#805f42]">
                  <tr>
                    <th className="px-4 py-3">Bahan</th>
                    <th className="px-4 py-3 text-right">Sistem</th>
                    <th className="px-4 py-3 text-right">Fisik</th>
                    <th className="px-4 py-3 text-right">Selisih</th>
                    <th className="px-4 py-3">Status</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#eadccf]">
                  {(selectedOpname.items || []).map((item) => {
                    const diff = Number(item.difference_quantity);
                    return (
                      <tr key={item.id}>
                        <td className="px-4 py-3">
                          <p className="font-bold">{item.ingredient_name}</p>
                          <p className="mt-1 text-xs text-[#92775f]">{item.unit}</p>
                        </td>
                        <td className="px-4 py-3 text-right tabular-nums">{formatQuantity(item.system_quantity)}</td>
                        <td className="px-4 py-3 text-right tabular-nums">{formatQuantity(item.counted_quantity)}</td>
                        <td className={diff < 0 ? "px-4 py-3 text-right font-bold text-red-700" : "px-4 py-3 text-right font-bold text-emerald-700"}>
                          {diff > 0 ? "+" : ""}{formatQuantity(item.difference_quantity)}
                        </td>
                        <td className="px-4 py-3 text-xs text-[#92775f]">
                          {item.stock_movement ? `Adjustment #${item.stock_movement.id}` : selectedOpname.status === "FINALIZED" ? "Tidak ada selisih" : "Belum diterapkan"}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>

            <div className="mt-4 flex flex-wrap items-center justify-between gap-3 text-xs text-[#92775f]">
              <span>Dibuat oleh {selectedOpname.created_by?.name || "—"}</span>
              {selectedOpname.finalized_at && <span>Final: {new Date(selectedOpname.finalized_at).toLocaleString("id-ID")}</span>}
              {selectedOpname.cancelled_at && <span>Dibatalkan: {new Date(selectedOpname.cancelled_at).toLocaleString("id-ID")}</span>}
            </div>
          </section>
        </div>
      )}
    </main>
  );
}
