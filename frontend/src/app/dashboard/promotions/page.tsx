"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type DiscountType = "PERCENTAGE" | "FIXED";

type Promotion = {
  id: number;
  code: string;
  name: string;
  description: string | null;
  discount_type: DiscountType;
  discount_value: number;
  max_discount: number | null;
  min_order_amount: number;
  starts_at: string;
  ends_at: string | null;
  usage_limit: number | null;
  redemption_count: number;
  is_active: boolean;
};

type PromotionForm = {
  code: string;
  name: string;
  description: string;
  discount_type: DiscountType;
  discount_value: string;
  max_discount: string;
  min_order_amount: string;
  starts_at: string;
  ends_at: string;
  usage_limit: string;
  is_active: boolean;
};

type ApiResult<T> = {
  data?: T;
  message?: string;
  errors?: Record<string, string[]>;
};

type Paginated<T> = {
  data: T[];
  total: number;
  current_page: number;
  last_page: number;
};

const rupiah = (value: number) =>
  new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(Number(value || 0));

const localDateTimeValue = (date: Date) => {
  const adjusted = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
  return adjusted.toISOString().slice(0, 16);
};

const toLocalDateTime = (value: string) => {
  if (!value) return "";
  return localDateTimeValue(new Date(value));
};

const emptyForm = (): PromotionForm => ({
  code: "",
  name: "",
  description: "",
  discount_type: "PERCENTAGE",
  discount_value: "10",
  max_discount: "",
  min_order_amount: "0",
  starts_at: localDateTimeValue(new Date()),
  ends_at: "",
  usage_limit: "",
  is_active: true,
});

function errorMessage(payload: ApiResult<unknown>, fallback: string) {
  return (
    (payload.errors ? Object.values(payload.errors).flat()[0] : null) ||
    payload.message ||
    fallback
  );
}

function discountLabel(promotion: Promotion) {
  if (promotion.discount_type === "PERCENTAGE") {
    const cap = promotion.max_discount
      ? ` · maks. ${rupiah(promotion.max_discount)}`
      : "";
    return `${promotion.discount_value}%${cap}`;
  }
  return rupiah(promotion.discount_value);
}

export default function PromotionsPage() {
  const [promotions, setPromotions] = useState<Promotion[]>([]);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"active" | "inactive" | "all">("all");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<PromotionForm>(emptyForm());

  const loadPromotions = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        search,
        status,
        per_page: "50",
        page: String(page),
      });
      const response = await apiRequest(`/promotions?${params.toString()}`);

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      const payload = (await response.json()) as ApiResult<Paginated<Promotion>>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat promosi."));
      }

      setPromotions(payload.data.data || []);
      setTotal(payload.data.total || 0);
      setLastPage(payload.data.last_page || 1);
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal memuat promosi."
      );
    } finally {
      setLoading(false);
    }
  }, [search, status, page]);

  useEffect(() => {
    queueMicrotask(() => {
      void loadPromotions();
    });
  }, [loadPromotions]);

  const openCreate = () => {
    setEditingId(null);
    setForm(emptyForm());
    setFormOpen(true);
    setError("");
    setSuccess("");
  };

  const openEdit = async (promotion: Promotion) => {
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/promotions/${promotion.id}`);
      const payload = (await response.json()) as ApiResult<Promotion>;

      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat detail promosi."));
      }

      const item = payload.data;
      setEditingId(item.id);
      setForm({
        code: item.code,
        name: item.name,
        description: item.description || "",
        discount_type: item.discount_type,
        discount_value: String(item.discount_value),
        max_discount: item.max_discount === null ? "" : String(item.max_discount),
        min_order_amount: String(item.min_order_amount),
        starts_at: toLocalDateTime(item.starts_at),
        ends_at: toLocalDateTime(item.ends_at || ""),
        usage_limit: item.usage_limit === null ? "" : String(item.usage_limit),
        is_active: item.is_active,
      });
      setFormOpen(true);
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal memuat promosi."
      );
    }
  };

  const savePromotion = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(
        editingId ? `/promotions/${editingId}` : "/promotions",
        {
          method: editingId ? "PUT" : "POST",
          body: JSON.stringify({
            code: form.code.trim().toUpperCase(),
            name: form.name.trim(),
            description: form.description.trim() || null,
            discount_type: form.discount_type,
            discount_value: Number(form.discount_value),
            max_discount:
              form.discount_type === "PERCENTAGE" && form.max_discount
                ? Number(form.max_discount)
                : null,
            min_order_amount: Number(form.min_order_amount),
            starts_at: form.starts_at,
            ends_at: form.ends_at || null,
            usage_limit: form.usage_limit ? Number(form.usage_limit) : null,
            is_active: form.is_active,
          }),
        }
      );
      const payload = (await response.json()) as ApiResult<Promotion>;

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal menyimpan promosi."));
      }

      setFormOpen(false);
      setSuccess(
        editingId ? "Promosi berhasil diperbarui." : "Promosi berhasil dibuat."
      );
      setPage(1);
      await loadPromotions();
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal menyimpan promosi."
      );
    } finally {
      setSaving(false);
    }
  };

  const toggleStatus = async (promotion: Promotion) => {
    const nextStatus = !promotion.is_active;
    if (!window.confirm(
      nextStatus
        ? `Aktifkan promosi ${promotion.code}?`
        : `Nonaktifkan promosi ${promotion.code}?`
    )) return;

    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(
        `/promotions/${promotion.id}/status`,
        {
          method: "PATCH",
          body: JSON.stringify({ is_active: nextStatus }),
        }
      );
      const payload = (await response.json()) as ApiResult<Promotion>;

      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal mengubah status promosi."));
      }

      setSuccess(
        nextStatus ? "Promosi berhasil diaktifkan." : "Promosi dinonaktifkan."
      );
      await loadPromotions();
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal mengubah status."
      );
    }
  };

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <header className="mb-7 flex flex-col gap-4 border-b border-[#e4d3c2] pb-6 sm:flex-row sm:items-end sm:justify-between">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              LABOR_STATION · PROMOTION ENGINE
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight sm:text-4xl">
              Promosi & Diskon
            </h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Atur kode promosi, nilai diskon, periode aktif, minimum belanja,
              dan kuota penggunaan. Nilai diskon selalu dihitung ulang di server.
            </p>
          </div>
          <nav className="flex flex-wrap gap-2 text-sm font-semibold">
            <Link
              href="/dashboard/transactions"
              className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-2.5 text-[#69452d] hover:bg-[#fbf3e9]"
            >
              POS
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
        {success && (
          <div role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {success}
          </div>
        )}

        <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
          <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">
                Promotion Catalog
              </p>
              <h2 className="mt-1 text-xl font-black">Daftar promosi</h2>
              <p className="mt-1 text-sm text-[#92775f]">{total} promosi terdaftar</p>
            </div>
            <button
              type="button"
              onClick={openCreate}
              className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923]"
            >
              + Buat Promosi
            </button>
          </div>

          <div className="mt-6 grid gap-3 sm:grid-cols-[1fr_180px_auto]">
            <label className="text-sm font-semibold">
              Cari kode atau nama
              <input
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                onKeyDown={(event) => {
                  if (event.key === "Enter") {
                    setPage(1);
                    setSearch(searchInput);
                  }
                }}
                placeholder="HEMAT10"
                className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
              />
            </label>
            <label className="text-sm font-semibold">
              Status
              <select
                value={status}
                onChange={(event) => { setPage(1); setStatus(event.target.value as typeof status); }}
                className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
              >
                <option value="all">Semua</option>
                <option value="active">Aktif</option>
                <option value="inactive">Nonaktif</option>
              </select>
            </label>
            <button
              type="button"
              onClick={() => { setPage(1); setSearch(searchInput); }}
              disabled={loading}
              className="self-end rounded-xl border border-[#ddc9b5] px-4 py-3 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6] disabled:opacity-50"
            >
              Cari
            </button>
          </div>

          <div className="mt-6 overflow-x-auto">
            <table className="w-full min-w-[850px] text-left text-sm">
              <thead>
                <tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                  <th className="px-3 py-3">Kode / Promosi</th>
                  <th className="px-3 py-3">Diskon</th>
                  <th className="px-3 py-3 text-right">Min. Belanja</th>
                  <th className="px-3 py-3 text-center">Pemakaian</th>
                  <th className="px-3 py-3">Periode</th>
                  <th className="px-3 py-3">Status</th>
                  <th className="px-3 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  <tr><td colSpan={7} className="px-3 py-12 text-center text-[#92775f]">Memuat promosi...</td></tr>
                ) : promotions.length === 0 ? (
                  <tr><td colSpan={7} className="px-3 py-12 text-center text-[#92775f]">Belum ada promosi yang cocok.</td></tr>
                ) : promotions.map((promotion) => (
                  <tr key={promotion.id} className="border-b border-[#f0e5da] last:border-0">
                    <td className="px-3 py-4">
                      <p className="font-black tracking-wide text-[#543923]">{promotion.code}</p>
                      <p className="mt-1 text-xs text-[#92775f]">{promotion.name}</p>
                    </td>
                    <td className="px-3 py-4 font-bold text-emerald-800">{discountLabel(promotion)}</td>
                    <td className="px-3 py-4 text-right">{rupiah(promotion.min_order_amount)}</td>
                    <td className="px-3 py-4 text-center">
                      {promotion.redemption_count}{promotion.usage_limit ? ` / ${promotion.usage_limit}` : " / ∞"}
                    </td>
                    <td className="px-3 py-4 text-xs text-[#80664e]">
                      <p>{new Date(promotion.starts_at).toLocaleString("id-ID")}</p>
                      <p className="mt-1">{promotion.ends_at ? new Date(promotion.ends_at).toLocaleString("id-ID") : "Tanpa batas akhir"}</p>
                    </td>
                    <td className="px-3 py-4">
                      <span className={promotion.is_active
                        ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800"
                        : "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"}>
                        {promotion.is_active ? "Aktif" : "Nonaktif"}
                      </span>
                    </td>
                    <td className="px-3 py-4 text-right">
                      <div className="flex justify-end gap-2">
                        <button
                          type="button"
                          onClick={() => void openEdit(promotion)}
                          className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                        >
                          Edit
                        </button>
                        <button
                          type="button"
                          onClick={() => void toggleStatus(promotion)}
                          className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                        >
                          {promotion.is_active ? "Nonaktifkan" : "Aktifkan"}
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <p className="text-xs text-[#a18b77]">Menampilkan {promotions.length} dari {total} promosi.</p>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={page <= 1 || loading}
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                  className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40"
                >
                  Sebelumnya
                </button>
                <span className="text-xs font-semibold text-[#80664e]">{page} / {lastPage}</span>
                <button
                  type="button"
                  disabled={page >= lastPage || loading}
                  onClick={() => setPage((current) => Math.min(lastPage, current + 1))}
                  className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40"
                >
                  Berikutnya
                </button>
              </div>
            </div>
          </div>
        </section>

        {formOpen && (
          <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <section
              role="dialog"
              aria-modal="true"
              aria-labelledby="promotion-form-title"
              className="max-h-[94vh] w-full max-w-2xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-2xl"
            >
              <div className="flex items-start justify-between border-b border-[#eadccf] p-5 sm:p-6">
                <div>
                  <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Promotion Rules</p>
                  <h2 id="promotion-form-title" className="mt-1 text-xl font-black">
                    {editingId ? "Edit Promosi" : "Buat Promosi"}
                  </h2>
                </div>
                <button
                  type="button"
                  onClick={() => setFormOpen(false)}
                  disabled={saving}
                  aria-label="Tutup formulir"
                  className="rounded-lg px-3 py-1 text-2xl text-[#92775f] hover:bg-[#f0e1d1]"
                >
                  ×
                </button>
              </div>

              <form onSubmit={savePromotion} className="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
                <label className="text-sm font-semibold">
                  Kode promosi *
                  <input
                    required
                    minLength={3}
                    maxLength={32}
                    pattern="[A-Za-z0-9_-]{3,32}"
                    value={form.code}
                    onChange={(event) => setForm((current) => ({ ...current, code: event.target.value.toUpperCase() }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 uppercase outline-none focus:border-[#9b795b]"
                    placeholder="HEMAT10"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Nama promosi *
                  <input
                    required
                    maxLength={150}
                    value={form.name}
                    onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="Diskon pelanggan baru"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Jenis diskon *
                  <select
                    value={form.discount_type}
                    onChange={(event) => setForm((current) => ({
                      ...current,
                      discount_type: event.target.value as DiscountType,
                      max_discount: event.target.value === "FIXED" ? "" : current.max_discount,
                    }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  >
                    <option value="PERCENTAGE">Persentase (%)</option>
                    <option value="FIXED">Nominal (Rp)</option>
                  </select>
                </label>
                <label className="text-sm font-semibold">
                  Nilai diskon *
                  <input
                    type="number"
                    required
                    min="1"
                    max={form.discount_type === "PERCENTAGE" ? "100" : "9223372036854775807"}
                    step="1"
                    value={form.discount_value}
                    onChange={(event) => setForm((current) => ({ ...current, discount_value: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                {form.discount_type === "PERCENTAGE" && (
                  <label className="text-sm font-semibold">
                    Batas maksimum diskon (Rp)
                    <input
                      type="number"
                      min="1"
                      max="9223372036854775807"
                      step="1"
                      value={form.max_discount}
                      onChange={(event) => setForm((current) => ({ ...current, max_discount: event.target.value }))}
                      className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                      placeholder="Kosongkan tanpa batas"
                    />
                  </label>
                )}
                <label className="text-sm font-semibold">
                  Minimum belanja (Rp) *
                  <input
                    type="number"
                    required
                    min="0"
                    max="9223372036854775807"
                    step="1"
                    value={form.min_order_amount}
                    onChange={(event) => setForm((current) => ({ ...current, min_order_amount: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Mulai berlaku *
                  <input
                    type="datetime-local"
                    required
                    value={form.starts_at}
                    onChange={(event) => setForm((current) => ({ ...current, starts_at: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Berakhir
                  <input
                    type="datetime-local"
                    value={form.ends_at}
                    min={form.starts_at}
                    onChange={(event) => setForm((current) => ({ ...current, ends_at: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                  />
                </label>
                <label className="text-sm font-semibold">
                  Batas penggunaan
                  <input
                    type="number"
                    min="1"
                    max="2147483647"
                    step="1"
                    value={form.usage_limit}
                    onChange={(event) => setForm((current) => ({ ...current, usage_limit: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="Kosongkan tanpa batas"
                  />
                </label>
                <label className="text-sm font-semibold sm:col-span-2">
                  Deskripsi
                  <textarea
                    rows={2}
                    maxLength={500}
                    value={form.description}
                    onChange={(event) => setForm((current) => ({ ...current, description: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="Keterangan internal promosi"
                  />
                </label>
                <label className="flex items-center gap-3 text-sm font-semibold sm:col-span-2">
                  <input
                    type="checkbox"
                    checked={form.is_active}
                    onChange={(event) => setForm((current) => ({ ...current, is_active: event.target.checked }))}
                    className="h-4 w-4 accent-[#69452d]"
                  />
                  Promosi aktif
                </label>
                <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:col-span-2 sm:flex-row sm:justify-end">
                  <button
                    type="button"
                    onClick={() => setFormOpen(false)}
                    disabled={saving}
                    className="rounded-xl border border-[#ddc9b5] px-5 py-3 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                  >
                    Batal
                  </button>
                  <button
                    type="submit"
                    disabled={saving}
                    className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923] disabled:opacity-50"
                  >
                    {saving ? "Menyimpan..." : editingId ? "Simpan Perubahan" : "Simpan Promosi"}
                  </button>
                </div>
              </form>
            </section>
          </div>
        )}

        <footer className="mt-8 border-t border-[#e4d3c2] pt-5 text-center text-xs text-[#a18b77]">
          LABOR_STATION · Promotion Management
        </footer>
      </div>
    </main>
  );
}
