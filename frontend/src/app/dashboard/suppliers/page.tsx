"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type Supplier = {
  id: number;
  name: string;
  contact_person: string | null;
  phone_e164: string | null;
  email: string | null;
  address?: string | null;
  notes?: string | null;
  is_active: boolean;
  stock_receipt_count: number;
  created_at: string | null;
  updated_at: string | null;
};

type SupplierForm = {
  name: string;
  contact_person: string;
  phone_e164: string;
  email: string;
  address: string;
  notes: string;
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

const emptyForm = (): SupplierForm => ({
  name: "",
  contact_person: "",
  phone_e164: "",
  email: "",
  address: "",
  notes: "",
});

function errorMessage(payload: ApiResult<unknown>, fallback: string) {
  return Object.values(payload.errors || {}).flat()[0] || payload.message || fallback;
}

export default function SuppliersPage() {
  const [suppliers, setSuppliers] = useState<Supplier[]>([]);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"active" | "inactive" | "all">("active");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<SupplierForm>(emptyForm());
  const [selected, setSelected] = useState<Supplier | null>(null);
  const [canManage, setCanManage] = useState(false);

  const loadSuppliers = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        search,
        status,
        per_page: "50",
        page: String(page),
      });
      const response = await apiRequest(`/suppliers?${params.toString()}`);

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      const payload = (await response.json()) as ApiResult<Paginated<Supplier>>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat data pemasok."));
      }

      setSuppliers(payload.data.data || []);
      setTotal(payload.data.total || 0);
      setLastPage(payload.data.last_page || 1);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat data pemasok.");
    } finally {
      setLoading(false);
    }
  }, [search, status, page]);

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
        const canView = owner || permissions.includes("supplier.view") || permissions.includes("supplier.manage");

        if (!canView) {
          if (active) {
            setError("Akun ini tidak memiliki izin melihat data pemasok.");
            setLoading(false);
          }
          return;
        }

        if (active) {
          setCanManage(owner || permissions.includes("supplier.manage"));
          void loadSuppliers();
        }
      } catch {
        if (active) window.location.replace("/");
      }
    }

    void verifyAccess();
    return () => { active = false; };
  }, [loadSuppliers]);

  const openCreate = () => {
    setEditingId(null);
    setForm(emptyForm());
    setFormOpen(true);
    setError("");
    setSuccess("");
  };

  const openEdit = async (supplier: Supplier) => {
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/suppliers/${supplier.id}`);
      const payload = (await response.json()) as ApiResult<Supplier>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat detail pemasok."));
      }

      const item = payload.data;
      setEditingId(item.id);
      setForm({
        name: item.name,
        contact_person: item.contact_person || "",
        phone_e164: item.phone_e164 || "",
        email: item.email || "",
        address: item.address || "",
        notes: item.notes || "",
      });
      setFormOpen(true);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail pemasok.");
    }
  };

  const saveSupplier = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(
        editingId ? `/suppliers/${editingId}` : "/suppliers",
        {
          method: editingId ? "PUT" : "POST",
          body: JSON.stringify({
            name: form.name.trim(),
            contact_person: form.contact_person.trim() || null,
            phone_e164: form.phone_e164.trim() || null,
            email: form.email.trim() || null,
            address: form.address.trim() || null,
            notes: form.notes.trim() || null,
          }),
        }
      );
      const payload = (await response.json()) as ApiResult<Supplier>;
      if (response.status === 401) {
        window.location.replace("/");
        return;
      }
      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal menyimpan pemasok."));
      }

      setFormOpen(false);
      setSuccess(editingId ? "Data pemasok berhasil diperbarui." : "Pemasok berhasil ditambahkan.");
      setPage(1);
      await loadSuppliers();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal menyimpan pemasok.");
    } finally {
      setSaving(false);
    }
  };

  const toggleStatus = async (supplier: Supplier) => {
    const nextStatus = !supplier.is_active;
    if (!window.confirm(
      nextStatus
        ? `Aktifkan pemasok ${supplier.name}?`
        : `Nonaktifkan pemasok ${supplier.name}? Pemasok tidak dapat dipakai untuk penerimaan stok baru.`
    )) return;

    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/suppliers/${supplier.id}/status`, {
        method: "PATCH",
        body: JSON.stringify({ is_active: nextStatus }),
      });
      const payload = (await response.json()) as ApiResult<Supplier>;
      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal mengubah status pemasok."));
      }
      setSuccess(nextStatus ? "Pemasok diaktifkan." : "Pemasok dinonaktifkan.");
      await loadSuppliers();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal mengubah status pemasok.");
    }
  };

  const showDetail = async (supplier: Supplier) => {
    try {
      const response = await apiRequest(`/suppliers/${supplier.id}`);
      const payload = (await response.json()) as ApiResult<Supplier>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat detail pemasok."));
      }
      setSelected(payload.data);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail pemasok.");
    }
  };

  return (
    <main className="min-h-screen bg-[#f7f0e8] text-[#392619]">
      <div className="mx-auto max-w-[1450px] space-y-7 p-4 sm:p-7 lg:p-9">
        <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">Procurement / Supplier Directory</p>
            <h1 className="mt-2 text-3xl font-black sm:text-4xl">Manajemen Pemasok</h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#92775f]">
              Kelola mitra pengadaan, kontak, status kerja sama, dan riwayat penerimaan stok yang terhubung.
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href="/dashboard/stock-receipts" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">Penerimaan Stok</Link>
            <Link href="/dashboard" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">Dashboard</Link>
          </div>
        </header>

        {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-medium text-red-700">{error}</div>}
        {success && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-medium text-emerald-800">{success}</div>}

        <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
          <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Supplier Registry</p>
              <h2 className="mt-1 text-xl font-black">Daftar pemasok</h2>
              <p className="mt-1 text-sm text-[#92775f]">{total} pemasok terdaftar</p>
            </div>
            {canManage && <button type="button" onClick={openCreate} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923]">+ Tambah Pemasok</button>}
          </div>

          <div className="mt-6 grid gap-3 sm:grid-cols-[1fr_180px_auto]">
            <label className="text-sm font-semibold">Cari pemasok
              <input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} onKeyDown={(event) => { if (event.key === "Enter") { setPage(1); setSearch(searchInput); } }} placeholder="Nama, kontak, email, telepon" className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
            </label>
            <label className="text-sm font-semibold">Status
              <select value={status} onChange={(event) => { setPage(1); setStatus(event.target.value as typeof status); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]">
                <option value="active">Aktif</option><option value="inactive">Nonaktif</option><option value="all">Semua</option>
              </select>
            </label>
            <button type="button" disabled={loading} onClick={() => { setPage(1); setSearch(searchInput); }} className="self-end rounded-xl border border-[#ddc9b5] px-4 py-3 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6] disabled:opacity-50">Cari</button>
          </div>

          <div className="mt-6 overflow-x-auto">
            <table className="w-full min-w-[850px] text-left text-sm">
              <thead><tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                <th className="px-3 py-3">Pemasok</th><th className="px-3 py-3">Kontak</th><th className="px-3 py-3 text-center">Penerimaan</th><th className="px-3 py-3">Status</th><th className="px-3 py-3 text-right">Aksi</th>
              </tr></thead>
              <tbody>
                {loading ? <tr><td colSpan={5} className="px-3 py-12 text-center text-[#92775f]">Memuat data pemasok...</td></tr>
                : suppliers.length === 0 ? <tr><td colSpan={5} className="px-3 py-12 text-center text-[#92775f]">Belum ada pemasok yang cocok.</td></tr>
                : suppliers.map((supplier) => <tr key={supplier.id} className="border-b border-[#f0e5da] last:border-0">
                  <td className="px-3 py-4"><p className="font-black text-[#543923]">{supplier.name}</p><p className="mt-1 text-xs text-[#92775f]">{supplier.email || "Email belum diisi"}</p></td>
                  <td className="px-3 py-4"><p>{supplier.contact_person || "—"}</p><p className="mt-1 text-xs text-[#92775f]">{supplier.phone_e164 || "Telepon belum diisi"}</p></td>
                  <td className="px-3 py-4 text-center font-bold">{supplier.stock_receipt_count}</td>
                  <td className="px-3 py-4"><span className={supplier.is_active ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800" : "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"}>{supplier.is_active ? "Aktif" : "Nonaktif"}</span></td>
                  <td className="px-3 py-4 text-right"><div className="flex justify-end gap-2">
                    <button type="button" onClick={() => void showDetail(supplier)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]">Detail</button>
                    {canManage && <><button type="button" onClick={() => void openEdit(supplier)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]">Edit</button><button type="button" onClick={() => void toggleStatus(supplier)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]">{supplier.is_active ? "Nonaktifkan" : "Aktifkan"}</button></>}
                  </div></td>
                </tr>)}
              </tbody>
            </table>
          </div>
          <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
            <p className="text-xs text-[#a18b77]">Menampilkan {suppliers.length} dari {total} pemasok.</p>
            <div className="flex items-center gap-2">
              <button type="button" disabled={page <= 1 || loading} onClick={() => setPage((current) => Math.max(1, current - 1))} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40">Sebelumnya</button>
              <span className="text-xs font-semibold text-[#80664e]">{page} / {lastPage}</span>
              <button type="button" disabled={page >= lastPage || loading} onClick={() => setPage((current) => Math.min(lastPage, current + 1))} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40">Berikutnya</button>
            </div>
          </div>
        </section>

        {formOpen && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
          <section role="dialog" aria-modal="true" aria-labelledby="supplier-form-title" className="max-h-[94vh] w-full max-w-2xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-2xl">
            <div className="flex items-start justify-between border-b border-[#eadccf] p-5 sm:p-6">
              <div><p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Supplier Profile</p><h2 id="supplier-form-title" className="mt-1 text-xl font-black">{editingId ? "Edit Pemasok" : "Tambah Pemasok"}</h2></div>
              <button type="button" onClick={() => setFormOpen(false)} disabled={saving} aria-label="Tutup formulir" className="rounded-lg px-3 py-1 text-2xl text-[#92775f] hover:bg-[#f0e1d1]">×</button>
            </div>
            <form onSubmit={saveSupplier} className="grid gap-4 p-5 sm:grid-cols-2 sm:p-6">
              <label className="text-sm font-semibold sm:col-span-2">Nama pemasok *<input required maxLength={150} value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="PT Kopi Nusantara" /></label>
              <label className="text-sm font-semibold">Nama kontak<input maxLength={150} value={form.contact_person} onChange={(event) => setForm((current) => ({ ...current, contact_person: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Nama PIC" /></label>
              <label className="text-sm font-semibold">Telepon (E.164)<input maxLength={16} value={form.phone_e164} onChange={(event) => setForm((current) => ({ ...current, phone_e164: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="+6281234567890" /></label>
              <label className="text-sm font-semibold sm:col-span-2">Email<input type="email" maxLength={254} value={form.email} onChange={(event) => setForm((current) => ({ ...current, email: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="sales@pemasok.id" /></label>
              <label className="text-sm font-semibold sm:col-span-2">Alamat<textarea rows={2} maxLength={1000} value={form.address} onChange={(event) => setForm((current) => ({ ...current, address: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Alamat pemasok" /></label>
              <label className="text-sm font-semibold sm:col-span-2">Catatan internal<textarea rows={3} maxLength={2000} value={form.notes} onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Catatan kerja sama dan pengadaan" /></label>
              <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:col-span-2 sm:flex-row sm:justify-end">
                <button type="button" onClick={() => setFormOpen(false)} disabled={saving} className="rounded-xl border border-[#ddc9b5] px-5 py-3 text-sm font-semibold text-[#69452d]">Batal</button>
                <button type="submit" disabled={saving} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{saving ? "Menyimpan..." : editingId ? "Simpan Perubahan" : "Simpan Pemasok"}</button>
              </div>
            </form>
          </section>
        </div>}

        {selected && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" onClick={() => setSelected(null)}>
          <section role="dialog" aria-modal="true" aria-labelledby="supplier-detail-title" onClick={(event) => event.stopPropagation()} className="w-full max-w-xl rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-6 shadow-2xl">
            <div className="flex items-start justify-between"><div><p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Supplier Detail</p><h2 id="supplier-detail-title" className="mt-1 text-xl font-black">{selected.name}</h2></div><button type="button" onClick={() => setSelected(null)} aria-label="Tutup detail" className="rounded-lg px-3 py-1 text-2xl text-[#92775f]">×</button></div>
            <dl className="mt-5 grid gap-4 sm:grid-cols-2">
              <div><dt className="text-xs text-[#92775f]">Kontak</dt><dd className="mt-1 font-semibold">{selected.contact_person || "—"}</dd></div>
              <div><dt className="text-xs text-[#92775f]">Telepon</dt><dd className="mt-1 font-semibold">{selected.phone_e164 || "—"}</dd></div>
              <div><dt className="text-xs text-[#92775f]">Email</dt><dd className="mt-1 font-semibold">{selected.email || "—"}</dd></div>
              <div><dt className="text-xs text-[#92775f]">Penerimaan stok</dt><dd className="mt-1 font-semibold">{selected.stock_receipt_count}</dd></div>
              <div className="sm:col-span-2"><dt className="text-xs text-[#92775f]">Alamat</dt><dd className="mt-1 whitespace-pre-wrap font-semibold">{selected.address || "—"}</dd></div>
              <div className="sm:col-span-2"><dt className="text-xs text-[#92775f]">Catatan internal</dt><dd className="mt-1 whitespace-pre-wrap font-semibold">{selected.notes || "—"}</dd></div>
            </dl>
          </section>
        </div>}

        <footer className="border-t border-[#e4d3c2] pt-5 text-center text-xs text-[#a18b77]">LABOR_STATION · Supplier Management</footer>
      </div>
    </main>
  );
}
