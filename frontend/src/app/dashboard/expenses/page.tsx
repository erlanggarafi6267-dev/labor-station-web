"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type PermissionUser = {
  id: number;
  name: string;
  email: string;
  role: string | null;
  permissions: string[];
};

type ExpenseCategory = {
  id: number;
  name: string;
  slug: string;
};

type Expense = {
  id: number;
  expense_category_id: number;
  user_id: number;
  description: string;
  amount: number;
  expense_date: string;
  notes: string | null;
  category: ExpenseCategory | null;
  user: { id: number; name: string } | null;
};

type Pagination<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
  per_page: number;
};

type ExpenseForm = {
  expense_category_id: string;
  description: string;
  amount: string;
  expense_date: string;
  notes: string;
};

type ApiPayload<T> = {
  message?: string;
  data?: T;
  errors?: Record<string, string[]>;
};

const EMPTY_FORM: ExpenseForm = {
  expense_category_id: "",
  description: "",
  amount: "",
  expense_date: "",
  notes: "",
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
  if (!value) return "-";
  const date = new Date(`${value.slice(0, 10)}T00:00:00`);
  if (Number.isNaN(date.getTime())) return "-";
  return date.toLocaleDateString("id-ID", {
    day: "2-digit",
    month: "short",
    year: "numeric",
  });
}

function errorMessage(payload: ApiPayload<unknown>, fallback: string): string {
  const firstError = payload.errors
    ? Object.values(payload.errors)[0]?.[0]
    : undefined;
  return firstError || payload.message || fallback;
}

async function readPayload<T>(response: Response): Promise<T> {
  return response.json().catch(() => ({} as T));
}

export default function ExpensesPage() {
  const [user, setUser] = useState<PermissionUser | null>(null);
  const [authChecking, setAuthChecking] = useState(true);
  const [categories, setCategories] = useState<ExpenseCategory[]>([]);
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [pagination, setPagination] = useState<Pagination<Expense> | null>(null);

  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [modalOpen, setModalOpen] = useState(false);
  const [editingExpense, setEditingExpense] = useState<Expense | null>(null);
  const [form, setForm] = useState<ExpenseForm>(EMPTY_FORM);
  const [saving, setSaving] = useState(false);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [loggingOut, setLoggingOut] = useState(false);

  const permissions = user?.permissions;
  const hasPermission = useCallback(
    (permission: string) =>
      (permissions ?? []).includes("*") || (permissions ?? []).includes(permission),
    [permissions]
  );
  const canView = hasPermission("expense.view");
  const canCreate = hasPermission("expense.create");
  const canUpdate = hasPermission("expense.update");
  const canDelete = hasPermission("expense.delete");
  const canUseExpenses = canView || canCreate || canUpdate;

  const request = useCallback(async <T,>(
    path: string,
    options: RequestInit = {}
  ): Promise<T> => {
    const response = await apiRequest(path, options);
    const payload = await readPayload<ApiPayload<T>>(response);

    if (response.status === 401) {
      window.location.replace("/");
      throw new Error("Sesi login telah berakhir.");
    }

    if (!response.ok) {
      if (response.status === 403) {
        throw new Error("Akun ini tidak memiliki izin untuk tindakan tersebut.");
      }
      throw new Error(errorMessage(payload, "Permintaan ke server gagal."));
    }

    return payload.data as T;
  }, []);

  useEffect(() => {
    let active = true;

    async function verifySession() {
      try {
        const response = await apiRequest("/me");
        const payload = await readPayload<{ user?: PermissionUser }>(response);

        if (!response.ok || !payload.user?.id) {
          window.location.replace("/");
          return;
        }

        if (active) setUser(payload.user);
      } catch {
        if (active) window.location.replace("/");
      } finally {
        if (active) setAuthChecking(false);
      }
    }

    void verifySession();

    return () => {
      active = false;
    };
  }, []);

  const loadCategories = useCallback(async () => {
    const result = await request<ExpenseCategory[]>("/expense-categories");
    setCategories(Array.isArray(result) ? result : []);
  }, [request]);

  const loadExpenses = useCallback(async () => {
    if (!canView) return;

    setLoading(true);
    setError("");

    try {
      const params = new URLSearchParams({
        page: String(page),
        per_page: "15",
      });
      if (search) params.set("search", search);
      if (categoryFilter) params.set("category_id", categoryFilter);
      if (dateFrom) params.set("date_from", dateFrom);
      if (dateTo) params.set("date_to", dateTo);

      const result = await request<Pagination<Expense>>(
        `/expenses?${params.toString()}`
      );
      setExpenses(Array.isArray(result?.data) ? result.data : []);
      setPagination(result);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal memuat pengeluaran.");
    } finally {
      setLoading(false);
    }
  }, [canView, request, page, search, categoryFilter, dateFrom, dateTo]);

  useEffect(() => {
    if (!user || !canUseExpenses) return;
    queueMicrotask(() => {
      void loadCategories().catch((err: unknown) => {
        setError(err instanceof Error ? err.message : "Gagal memuat kategori.");
      });
    });
  }, [user, canUseExpenses, loadCategories]);

  useEffect(() => {
    if (!user || !canView) return;
    queueMicrotask(() => {
      void loadExpenses();
    });
  }, [user, canView, loadExpenses]);

  const totalAmount = useMemo(
    () => expenses.reduce((total, expense) => total + Number(expense.amount || 0), 0),
    [expenses]
  );

  function applyFilters(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (dateFrom && dateTo && dateTo < dateFrom) {
      setError("Tanggal akhir tidak boleh lebih awal dari tanggal awal.");
      return;
    }
    setError("");
    setPage(1);
    setSearch(searchInput.trim());
  }

  function openCreateModal() {
    setEditingExpense(null);
    setForm({
      ...EMPTY_FORM,
      expense_category_id: categories[0] ? String(categories[0].id) : "",
      expense_date: localDate(new Date()),
    });
    setError("");
    setModalOpen(true);
  }

  function openEditModal(expense: Expense) {
    setEditingExpense(expense);
    setForm({
      expense_category_id: String(expense.expense_category_id),
      description: expense.description,
      amount: String(expense.amount),
      expense_date: expense.expense_date.slice(0, 10),
      notes: expense.notes || "",
    });
    setError("");
    setModalOpen(true);
  }

  async function saveExpense(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (saving) return;

    const amount = Number(form.amount);
    if (!Number.isSafeInteger(amount) || amount < 1) {
      setError("Nominal harus berupa bilangan bulat positif yang valid.");
      return;
    }

    setSaving(true);
    setError("");
    setNotice("");

    try {
      const payload = {
        expense_category_id: Number(form.expense_category_id),
        description: form.description.trim(),
        amount,
        expense_date: form.expense_date,
        notes: form.notes.trim() || null,
      };

      await request(
        editingExpense ? `/expenses/${editingExpense.id}` : "/expenses",
        {
          method: editingExpense ? "PUT" : "POST",
          body: JSON.stringify(payload),
        }
      );

      setModalOpen(false);
      setEditingExpense(null);
      setForm(EMPTY_FORM);
      setNotice(editingExpense ? "Pengeluaran berhasil diperbarui." : "Pengeluaran berhasil ditambahkan.");
      if (page !== 1) setPage(1);
      else await loadExpenses();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan pengeluaran.");
    } finally {
      setSaving(false);
    }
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

      const payload = await readPayload<ApiPayload<unknown>>(response);
      setError(errorMessage(payload, "Logout gagal. Sesi masih aktif."));
    } catch {
      setError("Tidak dapat menghubungi server. Sesi belum dipastikan berakhir.");
    } finally {
      setLoggingOut(false);
    }
  }

  async function deleteExpense(expense: Expense) {
    if (!canDelete || deletingId !== null) return;
    const confirmed = window.confirm(
      `Hapus pengeluaran "${expense.description}" sebesar ${rupiah(expense.amount)}?`
    );
    if (!confirmed) return;

    setDeletingId(expense.id);
    setError("");
    setNotice("");

    try {
      await request(`/expenses/${expense.id}`, { method: "DELETE" });
      setNotice("Pengeluaran berhasil dihapus.");
      await loadExpenses();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menghapus pengeluaran.");
    } finally {
      setDeletingId(null);
    }
  }

  if (authChecking) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f7f0e8] text-sm font-semibold text-[#72543d]">
        Memverifikasi sesi...
      </main>
    );
  }

  if (!user || !canUseExpenses) {
    return (
      <main className="flex min-h-screen items-center justify-center bg-[#f7f0e8] p-6">
        <section className="max-w-md rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center shadow-sm">
          <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#a17c5c]">Access restricted</p>
          <h1 className="mt-3 text-2xl font-black text-[#392619]">Akses Pengeluaran Ditolak</h1>
          <p className="mt-2 text-sm leading-6 text-[#80664e]">Akun ini belum memiliki permission untuk modul pengeluaran.</p>
          <Link href="/dashboard" className="mt-6 inline-flex rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white">Kembali ke Dashboard</Link>
        </section>
      </main>
    );
  }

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
              <Link
                key={item.href}
                href={item.href}
                onClick={() => setSidebarOpen(false)}
                aria-current={item.href === "/dashboard/expenses" ? "page" : undefined}
                className={`flex items-center gap-3 rounded-xl px-3 py-3 text-sm font-semibold transition ${item.href === "/dashboard/expenses" ? "bg-[#543923] text-white shadow-sm" : "text-[#80664e] hover:bg-[#f3e8dc] hover:text-[#392619]"}`}
              >
                <span className="w-5 text-center text-base">{item.icon}</span>
                {item.label}
              </Link>
            ))}
          </nav>
          <div className="mt-auto rounded-2xl bg-[#f3e8dc] p-4">
            <p className="text-xs font-bold text-[#543923]">{user.name}</p>
            <p className="mt-1 truncate text-[11px] text-[#80664e]">{user.email}</p>
            <p className="mt-2 text-[10px] font-bold uppercase tracking-wider text-[#a17c5c]">{user.role || "User"}</p>
            <button
              type="button"
              onClick={() => void handleLogout()}
              disabled={loggingOut}
              className="mt-4 w-full rounded-xl border border-[#ddc9b5] px-3 py-2 text-left text-xs font-bold text-[#69452d] transition hover:bg-white disabled:opacity-50"
            >
              {loggingOut ? "Keluar..." : "Keluar dari akun"}
            </button>
          </div>
        </aside>

        {sidebarOpen && (
          <button
            type="button"
            aria-label="Tutup navigasi"
            onClick={() => setSidebarOpen(false)}
            className="fixed inset-0 z-30 bg-black/35 lg:hidden"
          />
        )}

        <section className="min-w-0 flex-1 p-4 sm:p-6 lg:p-8">
          <header className="mb-7 flex items-center justify-between gap-4">
            <div className="flex items-center gap-3">
              <button
                type="button"
                onClick={() => setSidebarOpen(true)}
                aria-label="Buka navigasi"
                className="rounded-xl border border-[#ddc9b5] bg-[#fffaf4] px-3 py-2 text-lg lg:hidden"
              >☰</button>
              <div>
                <p className="text-[10px] font-bold uppercase tracking-[0.24em] text-[#a17c5c]">Finance · Expense control</p>
                <h1 className="mt-1 text-2xl font-black tracking-tight sm:text-3xl">Pengeluaran</h1>
                <p className="mt-1 text-xs text-[#92775f] sm:text-sm">Catat dan pantau biaya operasional coffee station.</p>
              </div>
            </div>
            {canCreate && (
              <button
                type="button"
                onClick={openCreateModal}
                disabled={categories.length === 0}
                className="shrink-0 rounded-xl bg-[#543923] px-4 py-3 text-xs font-bold text-white shadow-sm transition hover:bg-[#3f291a] disabled:cursor-not-allowed disabled:opacity-50 sm:px-5 sm:text-sm"
              >+ Tambah Pengeluaran</button>
            )}
          </header>

          {error && (
            <div role="alert" className="mb-5 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-medium text-red-700">{error}</div>
          )}
          {notice && (
            <div role="status" aria-live="polite" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">{notice}</div>
          )}

          {canView ? (
            <>
              <div className="mb-6 grid gap-4 sm:grid-cols-2">
                <article className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <p className="text-xs font-semibold text-[#92775f]">Total pada halaman ini</p>
                  <p className="mt-2 text-2xl font-black tracking-tight">{rupiah(totalAmount)}</p>
                  <p className="mt-1 text-[11px] text-[#a18b77]">Akumulasi dari hasil filter saat ini</p>
                </article>
                <article className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
                  <p className="text-xs font-semibold text-[#92775f]">Catatan ditemukan</p>
                  <p className="mt-2 text-2xl font-black tracking-tight">{pagination?.total ?? 0}</p>
                  <p className="mt-1 text-[11px] text-[#a18b77]">Maksimal 15 data per halaman</p>
                </article>
              </div>

              <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
                <form onSubmit={applyFilters} className="grid gap-3 border-b border-[#eadccf] p-4 sm:grid-cols-2 xl:grid-cols-5">
                  <label className="space-y-1 text-xs font-semibold text-[#80664e] xl:col-span-2">
                    Cari pengeluaran
                    <input
                      value={searchInput}
                      onChange={(event) => setSearchInput(event.target.value)}
                      maxLength={100}
                      placeholder="Deskripsi atau catatan..."
                      className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619] outline-none focus:border-[#8b674d]"
                    />
                  </label>
                  <label className="space-y-1 text-xs font-semibold text-[#80664e]">
                    Kategori
                    <select value={categoryFilter} onChange={(event) => { setCategoryFilter(event.target.value); setPage(1); }} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619]">
                      <option value="">Semua kategori</option>
                      {categories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
                    </select>
                  </label>
                  <label className="space-y-1 text-xs font-semibold text-[#80664e]">
                    Dari tanggal
                    <input type="date" value={dateFrom} onChange={(event) => { setDateFrom(event.target.value); setPage(1); }} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619]" />
                  </label>
                  <label className="space-y-1 text-xs font-semibold text-[#80664e]">
                    Sampai tanggal
                    <input type="date" value={dateTo} onChange={(event) => { setDateTo(event.target.value); setPage(1); }} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm font-normal text-[#392619]" />
                  </label>
                  <div className="flex items-end gap-2 sm:col-span-2 xl:col-span-5">
                    <button type="submit" className="rounded-xl bg-[#543923] px-4 py-2.5 text-xs font-bold text-white">Terapkan Filter</button>
                    <button type="button" onClick={() => { setSearchInput(""); setSearch(""); setCategoryFilter(""); setDateFrom(""); setDateTo(""); setPage(1); setError(""); }} className="rounded-xl border border-[#ddc9b5] px-4 py-2.5 text-xs font-bold text-[#69452d]">Reset</button>
                    <button type="button" onClick={() => void loadExpenses()} disabled={loading} className="ml-auto rounded-xl border border-[#ddc9b5] px-4 py-2.5 text-xs font-bold text-[#69452d] disabled:opacity-50">↻ Refresh</button>
                  </div>
                </form>

                <div className="overflow-x-auto">
                  <table className="w-full min-w-[850px] text-left text-sm">
                    <thead className="bg-[#f5eee6] text-[10px] uppercase tracking-[0.14em] text-[#80664e]">
                      <tr>
                        <th className="px-5 py-4">Tanggal</th>
                        <th className="px-5 py-4">Deskripsi</th>
                        <th className="px-5 py-4">Kategori</th>
                        <th className="px-5 py-4">Dicatat oleh</th>
                        <th className="px-5 py-4 text-right">Nominal</th>
                        <th className="px-5 py-4 text-right">Aksi</th>
                      </tr>
                    </thead>
                    <tbody className="divide-y divide-[#eee2d7]">
                      {loading ? (
                        <tr><td colSpan={6} className="px-5 py-14 text-center text-sm text-[#92775f]">Memuat data pengeluaran...</td></tr>
                      ) : expenses.length === 0 ? (
                        <tr><td colSpan={6} className="px-5 py-14 text-center">
                          <p className="font-bold text-[#69452d]">Belum ada pengeluaran</p>
                          <p className="mt-1 text-xs text-[#a18b77]">Ubah filter atau tambahkan catatan pengeluaran baru.</p>
                        </td></tr>
                      ) : expenses.map((expense) => (
                        <tr key={expense.id} className="transition hover:bg-[#fffdf9]">
                          <td className="whitespace-nowrap px-5 py-4 text-xs text-[#80664e]">{dateLabel(expense.expense_date)}</td>
                          <td className="max-w-[300px] px-5 py-4">
                            <p className="font-bold text-[#392619]">{expense.description}</p>
                            {expense.notes && <p className="mt-1 line-clamp-2 text-xs text-[#92775f]">{expense.notes}</p>}
                          </td>
                          <td className="px-5 py-4"><span className="rounded-full bg-[#efe1d2] px-3 py-1.5 text-xs font-bold text-[#69452d]">{expense.category?.name || "Kategori tidak tersedia"}</span></td>
                          <td className="px-5 py-4 text-xs text-[#80664e]">{expense.user?.name || "-"}</td>
                          <td className="whitespace-nowrap px-5 py-4 text-right font-extrabold tabular-nums">{rupiah(Number(expense.amount))}</td>
                          <td className="px-5 py-4">
                            <div className="flex justify-end gap-2">
                              {canUpdate && <button type="button" onClick={() => openEditModal(expense)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f5eee6]">Edit</button>}
                              {canDelete && <button type="button" onClick={() => void deleteExpense(expense)} disabled={deletingId === expense.id} className="rounded-lg border border-red-200 px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50">{deletingId === expense.id ? "..." : "Hapus"}</button>}
                            </div>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>

                <footer className="flex flex-col gap-3 border-t border-[#eadccf] px-5 py-4 text-xs text-[#92775f] sm:flex-row sm:items-center sm:justify-between">
                  <span>Menampilkan {expenses.length} dari {pagination?.total ?? 0} pengeluaran</span>
                  <div className="flex items-center gap-2">
                    <button type="button" disabled={!pagination || page <= 1 || loading} onClick={() => setPage((current) => current - 1)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 font-semibold disabled:opacity-40">Sebelumnya</button>
                    <span className="min-w-16 text-center">{pagination?.current_page ?? 1} / {pagination?.last_page ?? 1}</span>
                    <button type="button" disabled={!pagination || page >= pagination.last_page || loading} onClick={() => setPage((current) => current + 1)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 font-semibold disabled:opacity-40">Berikutnya</button>
                  </div>
                </footer>
              </section>
            </>
          ) : (
            <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-6 shadow-sm">
              <h2 className="text-lg font-black">Akses pencatatan tersedia</h2>
              <p className="mt-2 text-sm text-[#80664e]">Akun ini dapat membuat atau mengelola pengeluaran, tetapi tidak memiliki izin melihat daftar pengeluaran.</p>
            </section>
          )}

          <footer className="mt-8 border-t border-[#e4d3c2] pt-5 text-center text-[11px] text-[#a18b77]">LABOR_STATION Management System · Expense Control</footer>
        </section>
      </div>

      {modalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-[#21140f]/55 p-4 backdrop-blur-sm">
          <form onSubmit={saveExpense} className="my-auto w-full max-w-xl space-y-5 rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-6 shadow-2xl sm:p-8">
            <div className="flex items-start justify-between gap-4">
              <div>
                <p className="text-[10px] font-bold uppercase tracking-[0.2em] text-[#a17c5c]">Expense record</p>
                <h2 className="mt-1 text-xl font-black">{editingExpense ? "Edit Pengeluaran" : "Catat Pengeluaran"}</h2>
                <p className="mt-1 text-xs text-[#92775f]">Pastikan nominal dan tanggal sesuai bukti transaksi.</p>
              </div>
              <button type="button" aria-label="Tutup form" onClick={() => setModalOpen(false)} className="rounded-xl border border-[#ddc9b5] px-3 py-2 text-sm">✕</button>
            </div>

            {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

            <label className="block space-y-2 text-xs font-bold text-[#80664e]">
              Kategori Pengeluaran
              <select required value={form.expense_category_id} onChange={(event) => setForm({ ...form, expense_category_id: event.target.value })} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-normal text-[#392619]">
                <option value="" disabled>Pilih kategori</option>
                {categories.map((category) => <option key={category.id} value={category.id}>{category.name}</option>)}
              </select>
            </label>

            <label className="block space-y-2 text-xs font-bold text-[#80664e]">
              Deskripsi
              <input required maxLength={255} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} placeholder="Contoh: Pembelian biji kopi arabika" className="w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-normal text-[#392619] outline-none focus:border-[#8b674d]" />
            </label>

            <div className="grid gap-4 sm:grid-cols-2">
              <label className="block space-y-2 text-xs font-bold text-[#80664e]">
                Nominal (Rupiah)
                <input required type="number" min="1" step="1" inputMode="numeric" value={form.amount} onChange={(event) => setForm({ ...form, amount: event.target.value })} placeholder="50000" className="w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-normal text-[#392619] outline-none focus:border-[#8b674d]" />
              </label>
              <label className="block space-y-2 text-xs font-bold text-[#80664e]">
                Tanggal Pengeluaran
                <input required type="date" value={form.expense_date} onChange={(event) => setForm({ ...form, expense_date: event.target.value })} className="w-full rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-normal text-[#392619]" />
              </label>
            </div>

            <label className="block space-y-2 text-xs font-bold text-[#80664e]">
              Catatan (opsional)
              <textarea maxLength={5000} rows={3} value={form.notes} onChange={(event) => setForm({ ...form, notes: event.target.value })} placeholder="Tambahkan detail atau nomor bukti transaksi..." className="w-full resize-y rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-normal text-[#392619] outline-none focus:border-[#8b674d]" />
            </label>

            <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
              <button type="button" onClick={() => setModalOpen(false)} disabled={saving} className="rounded-xl border border-[#ddc9b5] px-5 py-3 text-sm font-bold text-[#69452d] disabled:opacity-50">Batal</button>
              <button type="submit" disabled={saving || categories.length === 0} className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white shadow-sm hover:bg-[#3f291a] disabled:opacity-50">{saving ? "Menyimpan..." : editingExpense ? "Simpan Perubahan" : "Simpan Pengeluaran"}</button>
            </div>
          </form>
        </div>
      )}
    </main>
  );
}
