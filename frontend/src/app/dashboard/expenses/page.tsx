"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";
import { useRouter } from "next/navigation";
import { apiRequest } from "@/lib/api";

type PermissionUser = {
  id: number;
  name: string;
  role: string;
  permissions: string[];
};

type ExpenseCategory = {
  id: number;
  name: string;
  description?: string | null;
};

type Expense = {
  id: number;
  expense_category_id: number;
  description: string;
  amount: number | string;
  expense_date: string;
  notes?: string | null;
  category?: ExpenseCategory | null;
  user?: { id: number; name: string } | null;
};

type Pagination = {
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

const EMPTY_PAGINATION: Pagination = {
  current_page: 1,
  last_page: 1,
  total: 0,
  per_page: 15,
};

const NAVIGATION = [
  { label: "Dashboard", href: "/dashboard" },
  { label: "Transaksi", href: "/dashboard/transactions" },
  { label: "Riwayat", href: "/dashboard/history" },
  { label: "Produk", href: "/dashboard/products" },
  { label: "Inventori", href: "/dashboard/inventory" },
  { label: "Pengeluaran", href: "/dashboard/expenses" },
  { label: "Laporan", href: "/dashboard/reports" },
  { label: "Audit Log", href: "/dashboard/activity" },
];

function todayDate(): string {
  const now = new Date();
  const offset = now.getTimezoneOffset() * 60_000;
  return new Date(now.getTime() - offset).toISOString().slice(0, 10);
}

function formatRupiah(value: number | string | undefined): string {
  const amount = Number(value || 0);
  return new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(Number.isFinite(amount) ? amount : 0);
}

function formatDate(value: string): string {
  const date = new Date(value + "T00:00:00");
  if (Number.isNaN(date.getTime())) return "-";

  return new Intl.DateTimeFormat("id-ID", {
    day: "2-digit",
    month: "long",
    year: "numeric",
  }).format(date);
}

type ApiPayload = {
  message?: string;
  data?: unknown;
  user?: unknown;
  [key: string]: unknown;
};

async function readResponse(response: Response): Promise<ApiPayload> {
  const raw: unknown = await response.json().catch(() => ({}));
  const result =
    typeof raw === "object" && raw !== null
      ? (raw as ApiPayload)
      : {};

  if (!response.ok) {
    if (response.status === 401) {
      window.location.replace("/");
    }

    throw new Error(
      result.message || `Permintaan gagal (${response.status}).`
    );
  }

  return result;
}

function createEmptyForm(): ExpenseForm {
  return {
    expense_category_id: "",
    description: "",
    amount: "",
    expense_date: todayDate(),
    notes: "",
  };
}

export default function ExpensesPage() {
  const router = useRouter();

  const [user, setUser] = useState<PermissionUser | null>(null);
  const [categories, setCategories] = useState<ExpenseCategory[]>([]);
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [pagination, setPagination] = useState<Pagination>(EMPTY_PAGINATION);

  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [categoryInput, setCategoryInput] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [dateFromInput, setDateFromInput] = useState("");
  const [dateToInput, setDateToInput] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [page, setPage] = useState(1);

  const [loading, setLoading] = useState(true);
  const [categoriesLoading, setCategoriesLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [deletingId, setDeletingId] = useState<number | null>(null);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const [modalOpen, setModalOpen] = useState(false);
  const [editingExpense, setEditingExpense] = useState<Expense | null>(null);
  const [form, setForm] = useState<ExpenseForm>(createEmptyForm());

  const permissions = user?.permissions ?? [];
  const isOwner = user?.role === "owner";
  const canView = isOwner || permissions.includes("expense.view");
  const canCreate = isOwner || permissions.includes("expense.create");
  const canUpdate = isOwner || permissions.includes("expense.update");
  const canDelete = isOwner || permissions.includes("expense.delete");

  useEffect(() => {
    let active = true;

    async function loadSession() {
      try {
        const response = await apiRequest("/me");
        const result = await readResponse(response);
        const currentUserValue = result.user ?? result;
        const currentUser =
          typeof currentUserValue === "object" && currentUserValue !== null
            ? (currentUserValue as Record<string, unknown>)
            : {};

        if (!currentUser.id) {
          window.location.replace("/");
          return;
        }

        if (!active) return;

        setUser({
          id: Number(currentUser.id),
          name: String(currentUser.name || "Pengguna"),
          role: String(currentUser.role || ""),
          permissions: Array.isArray(currentUser.permissions)
            ? currentUser.permissions.filter(
                (permission): permission is string =>
                  typeof permission === "string"
              )
            : [],
        });
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error
              ? err.message
              : "Gagal memverifikasi sesi pengguna."
          );
          setLoading(false);
        }
      }
    }

    void loadSession();

    return () => {
      active = false;
    };
  }, []);

  const loadCategories = useCallback(async () => {
    try {
      const response = await apiRequest("/expense-categories");
      const result = await readResponse(response);
      setCategories(
        Array.isArray(result.data)
          ? (result.data as ExpenseCategory[])
          : []
      );
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : "Gagal mengambil kategori pengeluaran."
      );
    } finally {
      setCategoriesLoading(false);
    }
  }, []);

  const loadExpenses = useCallback(async () => {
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

      const response = await apiRequest(`/expenses?${params.toString()}`);
      const result = await readResponse(response);
      const payload =
        typeof result.data === "object" && result.data !== null
          ? (result.data as {
              data?: unknown;
              current_page?: number;
              last_page?: number;
              total?: number;
              per_page?: number;
            })
          : {};

      setExpenses(
        Array.isArray(payload.data)
          ? (payload.data as Expense[])
          : []
      );
      setPagination({
        current_page: Number(payload.current_page || 1),
        last_page: Number(payload.last_page || 1),
        total: Number(payload.total || 0),
        per_page: Number(payload.per_page || 15),
      });
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : "Gagal mengambil data pengeluaran."
      );
      setExpenses([]);
    } finally {
      setLoading(false);
    }
  }, [categoryFilter, dateFrom, dateTo, page, search]);

  useEffect(() => {
    if (!user || !canView) return;

    let active = true;

    async function fetchCategories() {
      try {
        const response = await apiRequest("/expense-categories");
        const result = await readResponse(response);

        if (!active) return;

        setCategories(
          Array.isArray(result.data)
            ? (result.data as ExpenseCategory[])
            : []
        );
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error
              ? err.message
              : "Gagal mengambil kategori pengeluaran."
          );
        }
      } finally {
        if (active) setCategoriesLoading(false);
      }
    }

    void fetchCategories();

    return () => {
      active = false;
    };
  }, [user, canView]);

  useEffect(() => {
    if (!user || !canView) return;

    let active = true;

    async function fetchExpenses() {
      try {
        const params = new URLSearchParams({
          page: String(page),
          per_page: "15",
        });

        if (search) params.set("search", search);
        if (categoryFilter) params.set("category_id", categoryFilter);
        if (dateFrom) params.set("date_from", dateFrom);
        if (dateTo) params.set("date_to", dateTo);

        const response = await apiRequest(
          `/expenses?${params.toString()}`
        );
        const result = await readResponse(response);
        const payload =
          typeof result.data === "object" && result.data !== null
            ? (result.data as {
                data?: unknown;
                current_page?: number;
                last_page?: number;
                total?: number;
                per_page?: number;
              })
            : {};

        if (!active) return;

        setError("");
        setExpenses(
          Array.isArray(payload.data)
            ? (payload.data as Expense[])
            : []
        );
        setPagination({
          current_page: Number(payload.current_page || 1),
          last_page: Number(payload.last_page || 1),
          total: Number(payload.total || 0),
          per_page: Number(payload.per_page || 15),
        });
      } catch (err) {
        if (active) {
          setError(
            err instanceof Error
              ? err.message
              : "Gagal mengambil data pengeluaran."
          );
          setExpenses([]);
        }
      } finally {
        if (active) setLoading(false);
      }
    }

    void fetchExpenses();

    return () => {
      active = false;
    };
  }, [user, canView, page, search, categoryFilter, dateFrom, dateTo]);

  const pageTotal = useMemo(
    () => expenses.reduce((total, expense) => total + Number(expense.amount || 0), 0),
    [expenses]
  );

  const openCreateModal = () => {
    setEditingExpense(null);
    setForm({
      ...createEmptyForm(),
      expense_category_id: categories[0] ? String(categories[0].id) : "",
    });
    setError("");
    setSuccess("");
    setModalOpen(true);
  };

  const openEditModal = (expense: Expense) => {
    setEditingExpense(expense);
    setForm({
      expense_category_id: String(expense.expense_category_id),
      description: expense.description,
      amount: String(expense.amount),
      expense_date: expense.expense_date.slice(0, 10),
      notes: expense.notes || "",
    });
    setError("");
    setSuccess("");
    setModalOpen(true);
  };

  const updateForm = (key: keyof ExpenseForm, value: string) => {
    setForm((current) => ({ ...current, [key]: value }));
  };

  const submitFilters = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    if (dateFromInput && dateToInput && dateToInput < dateFromInput) {
      setError("Tanggal akhir tidak boleh lebih awal dari tanggal awal.");
      return;
    }

    setError("");
    setPage(1);
    setSearch(searchInput.trim());
    setCategoryFilter(categoryInput);
    setDateFrom(dateFromInput);
    setDateTo(dateToInput);
  };

  const resetFilters = () => {
    setSearchInput("");
    setSearch("");
    setCategoryInput("");
    setCategoryFilter("");
    setDateFromInput("");
    setDateToInput("");
    setDateFrom("");
    setDateTo("");
    setPage(1);
    setError("");
  };

  const submitExpense = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    if (saving) return;

    const amount = Number(form.amount);
    if (
      !form.expense_category_id ||
      !form.description.trim() ||
      !Number.isSafeInteger(amount) ||
      amount <= 0 ||
      !form.expense_date
    ) {
      setError("Lengkapi kategori, keterangan, tanggal, dan nominal yang valid.");
      return;
    }

    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const payload = {
        expense_category_id: Number(form.expense_category_id),
        description: form.description.trim(),
        amount,
        expense_date: form.expense_date,
        notes: form.notes.trim() || null,
      };

      const response = await apiRequest(
        editingExpense ? `/expenses/${editingExpense.id}` : "/expenses",
        {
          method: editingExpense ? "PUT" : "POST",
          body: JSON.stringify(payload),
        }
      );

      const result = await readResponse(response);
      setModalOpen(false);
      setSuccess(
        result.message ||
          (editingExpense
            ? "Pengeluaran berhasil diperbarui."
            : "Pengeluaran berhasil ditambahkan.")
      );

      if (!editingExpense && page !== 1) {
        setPage(1);
      } else {
        await loadExpenses();
      }
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : "Pengeluaran gagal disimpan."
      );
    } finally {
      setSaving(false);
    }
  };

  const deleteExpense = async (expense: Expense) => {
    if (deletingId !== null) return;

    const confirmed = window.confirm(
      `Hapus pengeluaran "${expense.description}"? Riwayat ini tidak dapat dipulihkan dari halaman ini.`
    );

    if (!confirmed) return;

    setDeletingId(expense.id);
    setError("");
    setSuccess("");

    try {
      const response = await apiRequest(`/expenses/${expense.id}`, {
        method: "DELETE",
      });
      const result = await readResponse(response);
      setSuccess(result.message || "Pengeluaran berhasil dihapus.");

      if (expenses.length === 1 && page > 1) {
        setPage((current) => current - 1);
      } else {
        await loadExpenses();
      }
    } catch (err) {
      setError(
        err instanceof Error
          ? err.message
          : "Pengeluaran gagal dihapus."
      );
    } finally {
      setDeletingId(null);
    }
  };

  if (user && !canView) {
    return (
      <main className="min-h-screen bg-[#f5eee6] p-6 text-[#392619]">
        <section className="mx-auto mt-16 max-w-lg rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center shadow-sm">
          <p className="text-3xl">◉</p>
          <h1 className="mt-4 text-2xl font-bold">Akses pengeluaran dibatasi</h1>
          <p className="mt-2 text-sm leading-6 text-[#92775f]">
            Akun ini belum memiliki izin untuk melihat data pengeluaran.
          </p>
          <button
            type="button"
            onClick={() => router.push("/dashboard")}
            className="mt-6 rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white"
          >
            Kembali ke Dashboard
          </button>
        </section>
      </main>
    );
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] p-4 text-[#392619] sm:p-6 lg:p-8">
      <div className="mx-auto max-w-7xl space-y-6">
        <header className="space-y-5">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.22em] text-[#a18468]">
                LABOR_STATION / FINANCE
              </p>
              <h1 className="mt-2 text-2xl font-black tracking-tight sm:text-3xl">
                Pengeluaran Operasional
              </h1>
              <p className="mt-1 text-sm text-[#92775f]">
                Catat, telusuri, dan kendalikan biaya operasional kedai.
              </p>
            </div>
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => router.push("/dashboard")}
                className="rounded-xl border border-[#ddc9b5] bg-[#fffaf4] px-4 py-3 text-sm font-semibold text-[#69452d] transition hover:bg-white"
              >
                ← Dashboard
              </button>
              {canCreate && (
                <button
                  type="button"
                  onClick={openCreateModal}
                  disabled={categoriesLoading || categories.length === 0}
                  className="rounded-xl bg-[#543923] px-4 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-[#69452d] disabled:cursor-not-allowed disabled:opacity-50"
                >
                  + Catat Pengeluaran
                </button>
              )}
            </div>
          </div>

          <nav className="flex gap-2 overflow-x-auto pb-1" aria-label="Navigasi dashboard">
            {NAVIGATION.map((item) => (
              <button
                key={item.href}
                type="button"
                onClick={() => router.push(item.href)}
                aria-current={item.href === "/dashboard/expenses" ? "page" : undefined}
                className={`shrink-0 rounded-full px-4 py-2 text-xs font-bold transition ${
                  item.href === "/dashboard/expenses"
                    ? "bg-[#543923] text-white"
                    : "border border-[#eadccf] bg-[#fffaf4] text-[#80664e] hover:bg-white"
                }`}
              >
                {item.label}
              </button>
            ))}
          </nav>
        </header>

        {error && !modalOpen && (
          <div role="alert" className="rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
            {error}
          </div>
        )}
        {success && (
          <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
            {success}
          </div>
        )}

        <section className="grid gap-4 sm:grid-cols-2">
          <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
            <p className="text-sm font-medium text-[#92775f]">Total catatan ditemukan</p>
            <p className="mt-3 text-2xl font-black tabular-nums">{pagination.total.toLocaleString("id-ID")}</p>
            <p className="mt-1 text-xs text-[#a18b77]">Mengikuti filter aktif</p>
          </div>
          <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm">
            <p className="text-sm font-medium text-[#92775f]">Nilai pada halaman ini</p>
            <p className="mt-3 text-2xl font-black tabular-nums">{formatRupiah(pageTotal)}</p>
            <p className="mt-1 text-xs text-[#a18b77]">Subtotal dari maksimal {pagination.per_page} catatan</p>
          </div>
        </section>

        <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-4 shadow-sm sm:p-5">
          <form onSubmit={submitFilters} className="grid gap-3 md:grid-cols-2 xl:grid-cols-[1.5fr_1fr_1fr_1fr_auto_auto] xl:items-end">
            <label className="block">
              <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Cari pengeluaran</span>
              <input
                value={searchInput}
                onChange={(event) => setSearchInput(event.target.value)}
                maxLength={100}
                placeholder="Keterangan atau catatan..."
                className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
              />
            </label>
            <label className="block">
              <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Kategori</span>
              <select
                value={categoryInput}
                onChange={(event) => setCategoryInput(event.target.value)}
                className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
              >
                <option value="">Semua kategori</option>
                {categories.map((category) => (
                  <option key={category.id} value={category.id}>{category.name}</option>
                ))}
              </select>
            </label>
            <label className="block">
              <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Dari tanggal</span>
              <input
                type="date"
                value={dateFromInput}
                onChange={(event) => setDateFromInput(event.target.value)}
                className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
              />
            </label>
            <label className="block">
              <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Sampai tanggal</span>
              <input
                type="date"
                value={dateToInput}
                min={dateFromInput || undefined}
                onChange={(event) => setDateToInput(event.target.value)}
                className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
              />
            </label>
            <button type="submit" className="rounded-xl bg-[#69452d] px-4 py-3 text-sm font-bold text-white transition hover:bg-[#543923]">
              Terapkan
            </button>
            <button type="button" onClick={resetFilters} className="rounded-xl border border-[#ddc9b5] bg-white px-4 py-3 text-sm font-semibold text-[#80664e] transition hover:bg-[#f8f1e9]">
              Reset
            </button>
          </form>
        </section>

        <section className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4] shadow-sm">
          <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#eadccf] px-5 py-4">
            <div>
              <h2 className="font-bold">Daftar pengeluaran</h2>
              <p className="mt-1 text-xs text-[#92775f]">
                {pagination.total.toLocaleString("id-ID")} catatan · Halaman {pagination.current_page} dari {pagination.last_page}
              </p>
            </div>
            <button
              type="button"
              onClick={() => void loadExpenses()}
              disabled={loading}
              className="rounded-lg border border-[#ddc9b5] bg-white px-3 py-2 text-xs font-bold text-[#69452d] disabled:opacity-50"
            >
              {loading ? "Memuat..." : "↻ Muat ulang"}
            </button>
          </div>

          {loading ? (
            <div className="p-12 text-center text-sm text-[#92775f]">Memuat data pengeluaran...</div>
          ) : expenses.length === 0 ? (
            <div className="p-12 text-center">
              <p className="text-3xl text-[#b99b7e]">◉</p>
              <h3 className="mt-3 font-bold">Belum ada pengeluaran</h3>
              <p className="mt-1 text-sm text-[#92775f]">
                Ubah filter atau catat pengeluaran pertama untuk periode ini.
              </p>
              {canCreate && categories.length > 0 && (
                <button type="button" onClick={openCreateModal} className="mt-5 rounded-xl bg-[#543923] px-4 py-3 text-sm font-bold text-white">
                  Catat pengeluaran
                </button>
              )}
            </div>
          ) : (
            <>
              <div className="overflow-x-auto">
                <table className="min-w-full text-left text-sm">
                  <thead className="bg-[#f7eee4] text-[11px] uppercase tracking-wider text-[#80664e]">
                    <tr>
                      <th className="px-5 py-3 font-bold">Tanggal</th>
                      <th className="px-5 py-3 font-bold">Keterangan</th>
                      <th className="px-5 py-3 font-bold">Kategori</th>
                      <th className="px-5 py-3 text-right font-bold">Nominal</th>
                      <th className="px-5 py-3 font-bold">Dicatat oleh</th>
                      {(canUpdate || canDelete) && <th className="px-5 py-3 text-right font-bold">Aksi</th>}
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-[#efe3d7]">
                    {expenses.map((expense) => (
                      <tr key={expense.id} className="transition hover:bg-[#fdf7ef]">
                        <td className="whitespace-nowrap px-5 py-4 text-[#80664e]">{formatDate(expense.expense_date)}</td>
                        <td className="min-w-[220px] px-5 py-4">
                          <p className="font-semibold text-[#392619]">{expense.description}</p>
                          {expense.notes && <p className="mt-1 max-w-xs truncate text-xs text-[#a18b77]" title={expense.notes}>{expense.notes}</p>}
                        </td>
                        <td className="whitespace-nowrap px-5 py-4">
                          <span className="rounded-full bg-[#efe1d2] px-3 py-1 text-xs font-semibold text-[#69452d]">
                            {expense.category?.name || "Kategori tidak tersedia"}
                          </span>
                        </td>
                        <td className="whitespace-nowrap px-5 py-4 text-right font-bold tabular-nums text-[#543923]">{formatRupiah(expense.amount)}</td>
                        <td className="whitespace-nowrap px-5 py-4 text-xs text-[#92775f]">{expense.user?.name || "-"}</td>
                        {(canUpdate || canDelete) && (
                          <td className="whitespace-nowrap px-5 py-4 text-right">
                            <div className="flex justify-end gap-2">
                              {canUpdate && (
                                <button type="button" onClick={() => openEditModal(expense)} className="rounded-lg border border-[#ddc9b5] bg-white px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f8f1e9]">
                                  Ubah
                                </button>
                              )}
                              {canDelete && (
                                <button
                                  type="button"
                                  onClick={() => void deleteExpense(expense)}
                                  disabled={deletingId === expense.id}
                                  className="rounded-lg border border-red-200 bg-white px-3 py-2 text-xs font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                                >
                                  {deletingId === expense.id ? "Menghapus..." : "Hapus"}
                                </button>
                              )}
                            </div>
                          </td>
                        )}
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>

              <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[#eadccf] px-5 py-4">
                <p className="text-xs text-[#92775f]">
                  Menampilkan {expenses.length} dari {pagination.total} catatan
                </p>
                <div className="flex gap-2">
                  <button
                    type="button"
                    disabled={page <= 1 || loading}
                    onClick={() => setPage((current) => Math.max(1, current - 1))}
                    className="rounded-lg border border-[#ddc9b5] bg-white px-3 py-2 text-xs font-bold text-[#69452d] disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    Sebelumnya
                  </button>
                  <button
                    type="button"
                    disabled={page >= pagination.last_page || loading}
                    onClick={() => setPage((current) => current + 1)}
                    className="rounded-lg border border-[#ddc9b5] bg-white px-3 py-2 text-xs font-bold text-[#69452d] disabled:cursor-not-allowed disabled:opacity-40"
                  >
                    Berikutnya
                  </button>
                </div>
              </div>
            </>
          )}
        </section>
      </div>

      {modalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-[#21140f]/60 p-3 backdrop-blur-sm">
          <section
            role="dialog"
            aria-modal="true"
            aria-labelledby="expense-modal-title"
            className="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-3xl border border-white/70 bg-[#fffaf4] p-5 shadow-2xl sm:p-7"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-[10px] font-bold uppercase tracking-[0.2em] text-[#a18468]">FINANCE / EXPENSE</p>
                <h2 id="expense-modal-title" className="mt-1 text-xl font-black text-[#392619]">
                  {editingExpense ? "Ubah pengeluaran" : "Catat pengeluaran"}
                </h2>
                <p className="mt-1 text-sm text-[#92775f]">Pastikan kategori, tanggal, dan nominal sesuai bukti transaksi.</p>
              </div>
              <button
                type="button"
                onClick={() => setModalOpen(false)}
                disabled={saving}
                aria-label="Tutup formulir"
                className="rounded-xl px-3 py-1 text-2xl text-[#92775f] hover:bg-[#f1e6da] disabled:opacity-50"
              >
                ×
              </button>
            </div>

            {error && (
              <div role="alert" className="mt-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>
            )}

            <form onSubmit={submitExpense} className="mt-5 space-y-4">
              <label className="block">
                <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Kategori pengeluaran</span>
                <select
                  value={form.expense_category_id}
                  onChange={(event) => updateForm("expense_category_id", event.target.value)}
                  required
                  disabled={categoriesLoading || categories.length === 0}
                  className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e] disabled:opacity-60"
                >
                  <option value="">Pilih kategori</option>
                  {categories.map((category) => (
                    <option key={category.id} value={category.id}>{category.name}</option>
                  ))}
                </select>
              </label>

              <label className="block">
                <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Keterangan</span>
                <input
                  value={form.description}
                  onChange={(event) => updateForm("description", event.target.value)}
                  maxLength={255}
                  required
                  placeholder="Contoh: Pembelian susu UHT"
                  className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
                />
              </label>

              <div className="grid gap-4 sm:grid-cols-2">
                <label className="block">
                  <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Nominal (Rp)</span>
                  <input
                    type="number"
                    min="1"
                    max={Number.MAX_SAFE_INTEGER}
                    step="1"
                    inputMode="numeric"
                    value={form.amount}
                    onChange={(event) => updateForm("amount", event.target.value)}
                    required
                    placeholder="50000"
                    className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
                  />
                </label>
                <label className="block">
                  <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Tanggal pengeluaran</span>
                  <input
                    type="date"
                    value={form.expense_date}
                    onChange={(event) => updateForm("expense_date", event.target.value)}
                    required
                    className="w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
                  />
                </label>
              </div>

              <label className="block">
                <span className="mb-1.5 block text-xs font-bold text-[#80664e]">Catatan <span className="font-normal text-[#a18b77]">(opsional)</span></span>
                <textarea
                  value={form.notes}
                  onChange={(event) => updateForm("notes", event.target.value)}
                  maxLength={5000}
                  rows={4}
                  placeholder="Tambahkan detail pembayaran atau nomor bukti..."
                  className="w-full resize-y rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 text-sm outline-none focus:border-[#92704e]"
                />
                <span className="mt-1 block text-right text-[11px] text-[#a18b77]">{form.notes.length}/5000</span>
              </label>

              <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:flex-row sm:justify-end">
                <button
                  type="button"
                  onClick={() => setModalOpen(false)}
                  disabled={saving}
                  className="rounded-xl border border-[#ddc9b5] bg-white px-5 py-3 text-sm font-semibold text-[#69452d] disabled:opacity-50"
                >
                  Batal
                </button>
                <button
                  type="submit"
                  disabled={saving || categoriesLoading || categories.length === 0}
                  className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white transition hover:bg-[#69452d] disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {saving ? "Menyimpan..." : editingExpense ? "Simpan perubahan" : "Simpan pengeluaran"}
                </button>
              </div>
            </form>
          </section>
        </div>
      )}
    </main>
  );
}
