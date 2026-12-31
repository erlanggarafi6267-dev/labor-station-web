"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";

const API_URL = (process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api").replace(/\/$/, "");
type Category = { id: number; name: string };
type Expense = {
  id: number; expense_category_id: number; description: string; amount: number | string;
  expense_date: string; notes: string | null; category: Category;
  user: { id: number; name: string };
};
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
type FormState = { expense_category_id: string; description: string; amount: string; expense_date: string; notes: string };
type ApiResult<T> = { data: T; message?: string; errors?: Record<string, string[]> };
const emptyForm: FormState = { expense_category_id: "", description: "", amount: "", expense_date: new Date().toISOString().slice(0, 10), notes: "" };

function readCookie(name: string): string | null {
  const found = document.cookie.split("; ").find((item) => item.startsWith(name + "="));
  return found ? decodeURIComponent(found.slice(name.length + 1)) : null;
}
async function csrfToken(): Promise<string> {
  let token = readCookie("XSRF-TOKEN");
  if (!token) {
    const response = await fetch(API_URL.replace(/\/api$/, "") + "/sanctum/csrf-cookie", { credentials: "include", headers: { Accept: "application/json" } });
    if (!response.ok) throw new Error("Gagal menyiapkan keamanan sesi.");
    token = readCookie("XSRF-TOKEN");
  }
  if (!token) throw new Error("CSRF token tidak ditemukan.");
  return token;
}
async function request<T>(path: string, options: RequestInit = {}): Promise<ApiResult<T>> {
  const method = (options.method || "GET").toUpperCase();
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  if (options.body) headers.set("Content-Type", "application/json");
  if (!["GET", "HEAD", "OPTIONS"].includes(method)) headers.set("X-XSRF-TOKEN", await csrfToken());
  const response = await fetch(API_URL + path, { ...options, method, headers, credentials: "include", cache: "no-store" });
  const body = await response.json().catch(() => ({})) as ApiResult<T>;
  if (response.status === 401) { window.location.replace("/"); throw new Error("Sesi login berakhir."); }
  if (!response.ok) {
    const validation = body.errors ? Object.values(body.errors)[0]?.[0] : undefined;
    throw new Error(validation || body.message || "Permintaan gagal diproses.");
  }
  return body;
}
function rupiah(value: number | string) {
  return new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(Number(value) || 0);
}
function dateLabel(value: string) {
  const date = new Date(value + "T00:00:00");
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString("id-ID", { day: "2-digit", month: "short", year: "numeric" });
}

export default function ExpensesPage() {
  const [expenses, setExpenses] = useState<Expense[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [page, setPage] = useState<Page<Expense> | null>(null);
  const [permissions, setPermissions] = useState<Set<string>>(new Set());
  const [permissionsReady, setPermissionsReady] = useState(false);
  const [search, setSearch] = useState("");
  const [categoryId, setCategoryId] = useState("");
  const [dateFrom, setDateFrom] = useState("");
  const [dateTo, setDateTo] = useState("");
  const [pageNumber, setPageNumber] = useState(1);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<Expense | null>(null);
  const [form, setForm] = useState<FormState>(emptyForm);

  const can = (permission: string) => permissions.has(permission);

  const load = useCallback(async (targetPage = 1, signal?: AbortSignal) => {
    setLoading(true); setError("");
    try {
      const params = new URLSearchParams({ page: String(targetPage) });
      if (search.trim()) params.set("search", search.trim());
      if (categoryId) params.set("category_id", categoryId);
      if (dateFrom) params.set("date_from", dateFrom);
      if (dateTo) params.set("date_to", dateTo);
      const result = await request<Page<Expense>>("/expenses?" + params.toString(), { signal });
      if (signal?.aborted) return;
      setPage(result.data); setExpenses(result.data.data || []); setPageNumber(result.data.current_page || targetPage);
    } catch (err) {
      if (!(err instanceof Error && err.name === "AbortError")) {
        setError(err instanceof Error ? err.message : "Gagal memuat pengeluaran.");
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }, [search, categoryId, dateFrom, dateTo]);

  useEffect(() => {
    let active = true;
    request<{ user: { role: string; permissions?: string[] } }>("/me")
      .then((result) => {
        if (!active) return;
        const user = result.data.user;
        const granted = user.role === "owner"
          ? new Set(["expense.view", "expense.create", "expense.update", "expense.delete"])
          : new Set(user.permissions || []);
        if (!granted.has("expense.view")) {
          window.location.replace("/");
          return;
        }
        setPermissions(granted);
        setPermissionsReady(true);
      })
      .catch(() => { if (active) window.location.replace("/"); });
    return () => { active = false; };
  }, []);

  useEffect(() => {
    if (!permissionsReady) return;
    let active = true;
    request<Category[]>("/expense-categories")
      .then((result) => { if (active) setCategories(result.data || []); })
      .catch((err) => { if (active) setError(err instanceof Error ? err.message : "Gagal memuat kategori pengeluaran."); });
    return () => { active = false; };
  }, [permissionsReady]);

  useEffect(() => {
    if (!permissionsReady) return;
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) void load(1, controller.signal);
    });
    return () => controller.abort();
  }, [permissionsReady, load]);

  const totalAmount = useMemo(() => expenses.reduce((sum, item) => sum + Number(item.amount || 0), 0), [expenses]);

  function openCreate() {
    setEditing(null); setForm({ ...emptyForm, expense_date: new Date().toISOString().slice(0, 10) });
    setError(""); setNotice(""); setModalOpen(true);
  }
  function openEdit(item: Expense) {
    setEditing(item);
    setForm({
      expense_category_id: String(item.expense_category_id), description: item.description,
      amount: String(item.amount), expense_date: item.expense_date.slice(0, 10), notes: item.notes || "",
    });
    setError(""); setNotice(""); setModalOpen(true);
  }
  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setSaving(true); setError(""); setNotice("");
    try {
      if (editing ? !can("expense.update") : !can("expense.create")) throw new Error("Akun tidak memiliki izin untuk tindakan ini.");
      const payload = {
        expense_category_id: Number(form.expense_category_id),
        description: form.description.trim(),
        amount: Number(form.amount),
        expense_date: form.expense_date,
        notes: form.notes.trim() || null,
      };
      await request<Expense>(editing ? "/expenses/" + editing.id : "/expenses", {
        method: editing ? "PUT" : "POST", body: JSON.stringify(payload),
      });
      setModalOpen(false); setNotice(editing ? "Pengeluaran berhasil diperbarui." : "Pengeluaran berhasil dicatat.");
      await load(pageNumber);
    } catch (err) { setError(err instanceof Error ? err.message : "Gagal menyimpan pengeluaran."); }
    finally { setSaving(false); }
  }
  async function remove(item: Expense) {
    if (!can("expense.delete")) { setError("Akun tidak memiliki izin menghapus pengeluaran."); return; }
    if (!window.confirm("Hapus catatan pengeluaran “" + item.description + "”? Aktivitas penghapusan tetap tercatat di audit log.")) return;
    setError(""); setNotice("");
    try {
      await request<unknown>("/expenses/" + item.id, { method: "DELETE" });
      setNotice("Catatan pengeluaran berhasil dihapus."); await load(pageNumber);
    } catch (err) { setError(err instanceof Error ? err.message : "Gagal menghapus pengeluaran."); }
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <aside className="fixed inset-y-0 left-0 hidden w-[250px] flex-col bg-[#302016] text-[#fff5e9] lg:flex">
        <div className="border-b border-white/10 px-6 py-7"><h1 className="text-lg font-black">LABOR_STATION</h1><p className="mt-1 text-[10px] tracking-[0.2em] text-[#d8bfa5]">MANAGEMENT SYSTEM</p></div>
        <nav className="space-y-1 px-4 py-6">{[["Dashboard","/dashboard"],["Transaksi","/dashboard/transactions"],["Riwayat Transaksi","/dashboard/history"],["Produk","/dashboard/products"],["Inventori","/dashboard/inventory"],["Pengeluaran","/dashboard/expenses"],["Laporan","/dashboard/reports"],["Audit Log","/dashboard/activity"]].map(([label,href]) => <a key={href} href={href} aria-current={href === "/dashboard/expenses" ? "page" : undefined} className={`block rounded-xl px-4 py-3 text-sm transition ${href === "/dashboard/expenses" ? "bg-[#e6c5a3] font-bold text-[#392619]" : "text-[#ead9c7] hover:bg-white/10"}`}>{label}</a>)}</nav>
      </aside>
      <section className="lg:ml-[250px]">
        <header className="flex flex-wrap items-center justify-between gap-3 border-b border-[#e8d9ca] bg-[#fffaf4] px-5 py-5 sm:px-8">
          <div><p className="text-xs uppercase tracking-[0.18em] text-[#92775f]">Keuangan & operasional</p><h2 className="mt-1 text-2xl font-black">Pengeluaran</h2><p className="mt-1 text-sm text-[#92775f]">Catat biaya usaha dengan jejak audit untuk setiap perubahan.</p></div>
          {can("expense.create") && <button onClick={openCreate} className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white hover:bg-[#69452d]">+ Catat Pengeluaran</button>}
        </header>
        <div className="space-y-5 p-5 sm:p-8">
          {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{error}</div>}
          {notice && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{notice}</div>}
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Catatan pada halaman</p><p className="mt-2 text-2xl font-black">{page?.total ?? 0}</p></div>
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Total pada halaman ini</p><p className="mt-2 text-xl font-black">{rupiah(totalAmount)}</p></div>
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Halaman</p><p className="mt-2 text-2xl font-black">{page?.current_page ?? 1} / {page?.last_page ?? 1}</p></div>
          </div>
          <div className="grid gap-3 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-4 md:grid-cols-4">
            <label className="text-xs font-semibold text-[#775b43]">Cari deskripsi / catatan<input value={search} onChange={(e) => setSearch(e.target.value)} maxLength={100} placeholder="Cari pengeluaran" className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm" /></label>
            <label className="text-xs font-semibold text-[#775b43]">Kategori<select value={categoryId} onChange={(e) => setCategoryId(e.target.value)} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm"><option value="">Semua kategori</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
            <label className="text-xs font-semibold text-[#775b43]">Dari tanggal<input type="date" value={dateFrom} max={dateTo || undefined} onChange={(e) => setDateFrom(e.target.value)} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm" /></label>
            <label className="text-xs font-semibold text-[#775b43]">Sampai tanggal<input type="date" value={dateTo} min={dateFrom || undefined} onChange={(e) => setDateTo(e.target.value)} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm" /></label>
          </div>
          <div className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4]">
            <div className="flex items-center justify-between border-b border-[#eadccf] px-5 py-4"><h3 className="font-bold">Riwayat Pengeluaran</h3><button onClick={() => void load(pageNumber)} className="text-sm font-semibold text-[#69452d] hover:underline">Muat ulang</button></div>
            {loading ? <p className="p-10 text-center text-sm text-[#92775f]">Memuat data...</p> : expenses.length === 0 ? <p className="p-10 text-center text-sm text-[#92775f]">Belum ada pengeluaran yang cocok.</p> :
              <div className="overflow-x-auto"><table className="w-full min-w-[780px] text-left text-sm"><thead className="bg-[#f2e7da] text-xs uppercase text-[#775b43]"><tr><th className="px-5 py-3">Tanggal</th><th className="px-5 py-3">Deskripsi</th><th className="px-5 py-3">Kategori</th><th className="px-5 py-3">Dicatat oleh</th><th className="px-5 py-3 text-right">Jumlah</th><th className="px-5 py-3 text-right">Aksi</th></tr></thead><tbody>{expenses.map((item) => <tr key={item.id} className="border-t border-[#eee1d4] hover:bg-[#fffdf9]"><td className="whitespace-nowrap px-5 py-4">{dateLabel(item.expense_date)}</td><td className="px-5 py-4"><p className="font-bold">{item.description}</p>{item.notes && <p className="mt-1 max-w-xs truncate text-xs text-[#92775f]">{item.notes}</p>}</td><td className="px-5 py-4">{item.category?.name || "—"}</td><td className="px-5 py-4">{item.user?.name || "—"}</td><td className="whitespace-nowrap px-5 py-4 text-right font-bold">{rupiah(item.amount)}</td><td className="px-5 py-4"><div className="flex justify-end gap-2">{can("expense.update") && <button onClick={() => openEdit(item)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 text-xs font-semibold">Edit</button>}{can("expense.delete") && <button onClick={() => void remove(item)} className="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700">Hapus</button>}</div></td></tr>)}</tbody></table></div>}
            <footer className="flex items-center justify-between border-t border-[#eadccf] px-5 py-4 text-sm"><span className="text-[#92775f]">Total {page?.total ?? 0} catatan</span><div className="flex gap-2"><button disabled={!page || page.current_page <= 1 || loading} onClick={() => void load(pageNumber - 1)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 disabled:opacity-40">Sebelumnya</button><button disabled={!page || page.current_page >= page.last_page || loading} onClick={() => void load(pageNumber + 1)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 disabled:opacity-40">Berikutnya</button></div></footer>
          </div>
        </div>
      </section>
      {modalOpen && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3 sm:p-6"><section role="dialog" aria-modal="true" aria-labelledby="expense-dialog-title" className="max-h-[94vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-[#fffaf4] shadow-2xl">
        <header className="flex items-center justify-between border-b border-[#eadccf] px-5 py-4"><div><h3 id="expense-dialog-title" className="text-lg font-black">{editing ? "Edit Pengeluaran" : "Catat Pengeluaran"}</h3><p className="mt-1 text-xs text-[#92775f]">Jumlah disimpan sebagai nilai Rupiah utuh.</p></div><button onClick={() => setModalOpen(false)} aria-label="Tutup formulir" className="rounded-lg px-3 py-2 text-xl">×</button></header>
        <form onSubmit={save} className="space-y-4 p-5">
          <label className="block text-sm font-semibold">Kategori<select required value={form.expense_category_id} onChange={(e) => setForm({...form,expense_category_id:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal"><option value="">Pilih kategori</option>{categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
          <label className="block text-sm font-semibold">Deskripsi<input required maxLength={255} value={form.description} onChange={(e) => setForm({...form,description:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
          <div className="grid gap-4 sm:grid-cols-2"><label className="block text-sm font-semibold">Jumlah (Rp)<input required type="number" min="1" max={Number.MAX_SAFE_INTEGER} step="1" value={form.amount} onChange={(e) => setForm({...form,amount:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label><label className="block text-sm font-semibold">Tanggal<input required type="date" value={form.expense_date} onChange={(e) => setForm({...form,expense_date:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label></div>
          <label className="block text-sm font-semibold">Catatan (opsional)<textarea maxLength={2000} rows={3} value={form.notes} onChange={(e) => setForm({...form,notes:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
          {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">{error}</p>}
          <footer className="flex justify-end gap-3 border-t border-[#eadccf] pt-4"><button type="button" onClick={() => setModalOpen(false)} className="rounded-xl border border-[#d9c5b1] px-4 py-3 text-sm font-semibold">Batal</button><button disabled={saving || categories.length === 0} type="submit" className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{saving ? "Menyimpan..." : "Simpan Pengeluaran"}</button></footer>
        </form>
      </section></div>}
    </main>
  );
}
