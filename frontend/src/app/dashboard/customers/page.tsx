"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type Customer = {
  id: number;
  name: string;
  phone_e164: string | null;
  email: string | null;
  notes?: string | null;
  is_active: boolean;
  transaction_count: number;
  created_at: string | null;
};

type CustomerForm = {
  name: string;
  phone_e164: string;
  email: string;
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

const emptyForm: CustomerForm = {
  name: "",
  phone_e164: "",
  email: "",
  notes: "",
};

function errorMessage(payload: ApiResult<unknown>, fallback: string) {
  return (
    (payload.errors ? Object.values(payload.errors).flat()[0] : null) ||
    payload.message ||
    fallback
  );
}

export default function CustomersPage() {
  const [customers, setCustomers] = useState<Customer[]>([]);
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<"active" | "inactive" | "all">("active");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<CustomerForm>(emptyForm);
  const [total, setTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);

  const loadCustomers = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        search,
        status,
        per_page: "100",
        page: String(page),
      });
      const response = await apiRequest(`/customers?${params.toString()}`);

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      const payload = (await response.json()) as ApiResult<Paginated<Customer>>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat data pelanggan."));
      }

      setCustomers(payload.data.data || []);
      setTotal(payload.data.total || 0);
      setLastPage(payload.data.last_page || 1);
    } catch (cause) {
      setError(
        cause instanceof Error
          ? cause.message
          : "Terjadi kesalahan saat memuat pelanggan."
      );
    } finally {
      setLoading(false);
    }
  }, [search, status, page]);

  useEffect(() => {
    queueMicrotask(() => {
      void loadCustomers();
    });
  }, [loadCustomers]);

  const openCreate = () => {
    setEditingId(null);
    setForm(emptyForm);
    setFormOpen(true);
    setError("");
    setSuccess("");
  };

  const openEdit = async (customer: Customer) => {
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/customers/${customer.id}`);
      const payload = (await response.json()) as ApiResult<Customer>;
      if (!response.ok || !payload.data) {
        throw new Error(errorMessage(payload, "Gagal memuat detail pelanggan."));
      }

      setEditingId(customer.id);
      setForm({
        name: payload.data.name,
        phone_e164: payload.data.phone_e164 || "",
        email: payload.data.email || "",
        notes: payload.data.notes || "",
      });
      setFormOpen(true);
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal memuat pelanggan."
      );
    }
  };

  const saveCustomer = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(
        editingId ? `/customers/${editingId}` : "/customers",
        {
          method: editingId ? "PUT" : "POST",
          body: JSON.stringify({
            name: form.name.trim(),
            phone_e164: form.phone_e164.trim() || null,
            email: form.email.trim() || null,
            notes: form.notes.trim() || null,
          }),
        }
      );
      const payload = (await response.json()) as ApiResult<Customer>;

      if (response.status === 401) {
        window.location.replace("/");
        return;
      }

      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal menyimpan pelanggan."));
      }

      setFormOpen(false);
      setForm(emptyForm);
      setSuccess(
        editingId
          ? "Data pelanggan berhasil diperbarui."
          : "Pelanggan berhasil ditambahkan."
      );
      await loadCustomers();
    } catch (cause) {
      setError(
        cause instanceof Error ? cause.message : "Gagal menyimpan pelanggan."
      );
    } finally {
      setSaving(false);
    }
  };

  const toggleStatus = async (customer: Customer) => {
    const nextStatus = !customer.is_active;
    const confirmed = window.confirm(
      nextStatus
        ? `Aktifkan kembali pelanggan ${customer.name}?`
        : `Nonaktifkan pelanggan ${customer.name}? Pelanggan tidak dapat dipilih untuk transaksi baru.`
    );
    if (!confirmed) return;

    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(
        `/customers/${customer.id}/status`,
        {
          method: "PATCH",
          body: JSON.stringify({ is_active: nextStatus }),
        }
      );
      const payload = (await response.json()) as ApiResult<Customer>;

      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal mengubah status pelanggan."));
      }

      setSuccess(
        nextStatus ? "Pelanggan berhasil diaktifkan." : "Pelanggan dinonaktifkan."
      );
      await loadCustomers();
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
              LABOR_STATION · CUSTOMER RELATIONSHIP
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight sm:text-4xl">
              Data Pelanggan
            </h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#80664e]">
              Simpan identitas pelanggan secara terstruktur, gunakan kembali
              saat transaksi, dan pertahankan snapshot nama pada setiap invoice.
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
        {success && (
          <div role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {success}
          </div>
        )}

        <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
          <div className="flex flex-col gap-4 md:flex-row md:items-end md:justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">
                Customer Directory
              </p>
              <h2 className="mt-1 text-xl font-black">Daftar pelanggan</h2>
              <p className="mt-1 text-sm text-[#92775f]">
                {total} data pelanggan terdaftar
              </p>
            </div>
            <button
              type="button"
              onClick={openCreate}
              className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white transition hover:bg-[#543923]"
            >
              + Tambah Pelanggan
            </button>
          </div>

          <div className="mt-6 grid gap-3 sm:grid-cols-[1fr_180px_auto]">
            <label className="text-sm font-semibold">
              Cari pelanggan
              <input
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                placeholder="Nama, nomor telepon, atau email"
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
                <option value="active">Aktif</option>
                <option value="inactive">Nonaktif</option>
                <option value="all">Semua</option>
              </select>
            </label>
            <button
              type="button"
              onClick={() => { setPage(1); setSearch(searchInput); }}
              disabled={loading}
              className="self-end rounded-xl border border-[#ddc9b5] px-4 py-3 text-sm font-semibold text-[#69452d] hover:bg-[#f5eee6] disabled:opacity-50"
            >
              {loading ? "Memuat..." : "Cari"}
            </button>
          </div>

          <div className="mt-6 overflow-x-auto">
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead>
                <tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                  <th className="px-3 py-3">Pelanggan</th>
                  <th className="px-3 py-3">Kontak</th>
                  <th className="px-3 py-3 text-center">Transaksi</th>
                  <th className="px-3 py-3">Status</th>
                  <th className="px-3 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody>
                {loading ? (
                  <tr>
                    <td colSpan={5} className="px-3 py-12 text-center text-[#92775f]">
                      Memuat data pelanggan...
                    </td>
                  </tr>
                ) : customers.length === 0 ? (
                  <tr>
                    <td colSpan={5} className="px-3 py-12 text-center text-[#92775f]">
                      Tidak ada pelanggan yang cocok dengan filter.
                    </td>
                  </tr>
                ) : customers.map((customer) => (
                  <tr key={customer.id} className="border-b border-[#f0e5da] last:border-0">
                    <td className="px-3 py-4">
                      <p className="font-bold text-[#543923]">{customer.name}</p>
                      <p className="mt-1 text-xs text-[#a18b77]">ID #{customer.id}</p>
                    </td>
                    <td className="px-3 py-4">
                      <p>{customer.phone_e164 || "-"}</p>
                      <p className="mt-1 text-xs text-[#92775f]">{customer.email || "-"}</p>
                    </td>
                    <td className="px-3 py-4 text-center font-semibold">
                      {customer.transaction_count}
                    </td>
                    <td className="px-3 py-4">
                      <span className={customer.is_active
                        ? "rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-bold text-emerald-800"
                        : "rounded-full bg-stone-200 px-2.5 py-1 text-xs font-bold text-stone-700"}>
                        {customer.is_active ? "Aktif" : "Nonaktif"}
                      </span>
                    </td>
                    <td className="px-3 py-4 text-right">
                      <div className="flex justify-end gap-2">
                        <button
                          type="button"
                          onClick={() => void openEdit(customer)}
                          className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] hover:bg-[#f5eee6]"
                        >
                          Edit
                        </button>
                        <button
                          type="button"
                          onClick={() => void toggleStatus(customer)}
                          className={customer.is_active
                            ? "rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50"
                            : "rounded-lg border border-emerald-200 px-3 py-2 text-xs font-semibold text-emerald-800 hover:bg-emerald-50"}
                        >
                          {customer.is_active ? "Nonaktifkan" : "Aktifkan"}
                        </button>
                      </div>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
            <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
              <p className="text-xs text-[#a18b77]">
                Menampilkan {customers.length} data pada halaman ini dari {total} pelanggan.
              </p>
              <div className="flex items-center gap-2">
                <button
                  type="button"
                  disabled={page <= 1 || loading}
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                  className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40"
                >
                  Sebelumnya
                </button>
                <span className="text-xs font-semibold text-[#80664e]">
                  {page} / {lastPage}
                </span>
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
              aria-labelledby="customer-form-title"
              className="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-2xl"
            >
              <div className="flex items-start justify-between border-b border-[#eadccf] p-5 sm:p-6">
                <div>
                  <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">
                    Customer Profile
                  </p>
                  <h2 id="customer-form-title" className="mt-1 text-xl font-black">
                    {editingId ? "Edit Pelanggan" : "Tambah Pelanggan"}
                  </h2>
                  <p className="mt-1 text-sm text-[#92775f]">
                    Nomor telepon gunakan format internasional E.164, misalnya +6281234567890.
                  </p>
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

              <form onSubmit={saveCustomer} className="space-y-4 p-5 sm:p-6">
                <label className="block text-sm font-semibold">
                  Nama pelanggan *
                  <input
                    required
                    maxLength={150}
                    value={form.name}
                    onChange={(event) => setForm((current) => ({ ...current, name: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="Nama lengkap"
                  />
                </label>
                <label className="block text-sm font-semibold">
                  Nomor telepon
                  <input
                    type="tel"
                    maxLength={16}
                    value={form.phone_e164}
                    onChange={(event) => setForm((current) => ({ ...current, phone_e164: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="+6281234567890"
                  />
                </label>
                <label className="block text-sm font-semibold">
                  Email
                  <input
                    type="email"
                    maxLength={254}
                    value={form.email}
                    onChange={(event) => setForm((current) => ({ ...current, email: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="pelanggan@example.com"
                  />
                </label>
                <label className="block text-sm font-semibold">
                  Catatan internal
                  <textarea
                    rows={3}
                    maxLength={2000}
                    value={form.notes}
                    onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))}
                    className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]"
                    placeholder="Catatan layanan yang relevan (opsional)"
                  />
                </label>

                <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:flex-row sm:justify-end">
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
                    {saving ? "Menyimpan..." : editingId ? "Simpan Perubahan" : "Simpan Pelanggan"}
                  </button>
                </div>
              </form>
            </section>
          </div>
        )}

        <footer className="mt-8 border-t border-[#e4d3c2] pt-5 text-center text-xs text-[#a18b77]">
          LABOR_STATION · Customer Management
        </footer>
      </div>
    </main>
  );
}
