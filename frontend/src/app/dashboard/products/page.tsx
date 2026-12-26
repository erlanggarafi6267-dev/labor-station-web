"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";

const API_URL = (process.env.NEXT_PUBLIC_API_URL || "http://localhost:8000/api").replace(/\/$/, "");

type Category = { id: number; name: string; is_active?: boolean };
type Price = { id: number; sales_channel: "OFFLINE" | "GRABFOOD"; price: number | string; is_active: boolean };
type Product = {
  id: number;
  name: string;
  sku: string | null;
  description: string | null;
  category_id: number;
  category: Category;
  is_active: boolean;
  offline_status: "AVAILABLE" | "UNAVAILABLE";
  grabfood_status: "AVAILABLE" | "UNAVAILABLE";
  temperature_options: ("HOT" | "ICED")[] | null;
  prices: Price[];
};
type Page<T> = { data: T[]; current_page: number; last_page: number; total: number };
type ApiResult<T> = { message?: string; data: T; errors?: Record<string, string[]> };
type ProductForm = {
  category_id: string;
  name: string;
  sku: string;
  description: string;
  offline_status: "AVAILABLE" | "UNAVAILABLE";
  grabfood_status: "AVAILABLE" | "UNAVAILABLE";
  hot: boolean;
  iced: boolean;
  offline_price: string;
  grabfood_price: string;
};

const initialForm: ProductForm = {
  category_id: "", name: "", sku: "", description: "",
  offline_status: "AVAILABLE", grabfood_status: "UNAVAILABLE",
  hot: false, iced: false, offline_price: "", grabfood_price: "",
};

function cookie(name: string): string | null {
  const item = document.cookie.split("; ").find((entry) => entry.startsWith(name + "="));
  return item ? decodeURIComponent(item.slice(name.length + 1)) : null;
}

async function csrf(): Promise<string> {
  let token = cookie("XSRF-TOKEN");
  if (!token) {
    const response = await fetch(API_URL.replace(/\/api$/, "") + "/sanctum/csrf-cookie", {
      credentials: "include", headers: { Accept: "application/json" },
    });
    if (!response.ok) throw new Error("Tidak dapat menyiapkan keamanan sesi.");
    token = cookie("XSRF-TOKEN");
  }
  if (!token) throw new Error("CSRF token tidak ditemukan. Muat ulang halaman.");
  return token;
}

async function api<T>(path: string, options: RequestInit = {}): Promise<ApiResult<T>> {
  const method = (options.method || "GET").toUpperCase();
  const headers = new Headers(options.headers);
  headers.set("Accept", "application/json");
  if (options.body) headers.set("Content-Type", "application/json");
  if (!["GET", "HEAD", "OPTIONS"].includes(method)) headers.set("X-XSRF-TOKEN", await csrf());
  const response = await fetch(API_URL + path, {
    ...options, method, headers, credentials: "include", cache: "no-store",
  });
  const body = await response.json().catch(() => ({})) as ApiResult<T>;
  if (response.status === 401) {
    window.location.replace("/");
    throw new Error("Sesi login berakhir.");
  }
  if (!response.ok) {
    const validation = body.errors ? Object.values(body.errors)[0]?.[0] : undefined;
    throw new Error(validation || body.message || "Permintaan gagal diproses.");
  }
  return body;
}

function rupiah(value: number | string): string {
  return new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(Number(value) || 0);
}

function statusLabel(value: string): string {
  return value === "AVAILABLE" ? "Tersedia" : "Tidak tersedia";
}

export default function ProductsPage() {
  const [products, setProducts] = useState<Product[]>([]);
  const [categories, setCategories] = useState<Category[]>([]);
  const [page, setPage] = useState<Page<Product> | null>(null);
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState("active");
  const [categoryId, setCategoryId] = useState("");
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<Product | null>(null);
  const [form, setForm] = useState<ProductForm>(initialForm);
  const [permissions, setPermissions] = useState<Set<string>>(new Set());
  const [permissionsReady, setPermissionsReady] = useState(false);

  const load = useCallback(async (requestedPage = 1, signal?: AbortSignal) => {
    setLoading(true); setError("");
    try {
      const params = new URLSearchParams({ page: String(requestedPage), per_page: "15", status });
      if (search.trim()) params.set("search", search.trim());
      if (categoryId) params.set("category_id", categoryId);
      const productResult = await api<Page<Product>>("/owner/products?" + params.toString(), { signal });
      if (signal?.aborted) return;
      let categoryList: Category[] = [];
      try {
        const categoryResult = await api<Page<Category>>("/product-categories?status=all&per_page=100", { signal });
        categoryList = categoryResult.data.data || [];
      } catch (err) {
        if (signal?.aborted || (err instanceof Error && err.name === "AbortError")) return;
        // A user can still browse products without category-management access.
      }
      if (signal?.aborted) return;
      setPage(productResult.data);
      setProducts(productResult.data.data || []);
      setCategories(categoryList);
    } catch (err) {
      if (!(err instanceof Error && err.name === "AbortError")) {
        setError(err instanceof Error ? err.message : "Gagal memuat produk.");
      }
    } finally {
      if (!signal?.aborted) setLoading(false);
    }
  }, [search, status, categoryId]);

  useEffect(() => {
    let active = true;
    api<{ user: { id: number; role: string; permissions?: string[] } }>("/me")
      .then((result) => {
        if (!active) return;
        const granted = result.data.user?.role === "owner"
          ? new Set(["product.view", "product.create", "product.update", "product.price.update", "product.status.update", "product.delete", "category.manage"])
          : new Set(result.data.user?.permissions || []);
        if (!result.data.user?.id || !granted.has("product.view")) {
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
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) void load(1, controller.signal);
    });
    return () => controller.abort();
  }, [permissionsReady, load]);

  const canCreate = permissions.has("product.create");
  const canUpdate = permissions.has("product.update");
  const canUpdatePrice = permissions.has("product.price.update");
  const canUpdateStatus = permissions.has("product.status.update");
  const canDelete = permissions.has("product.delete");

  const activeCount = useMemo(() => products.filter((product) => product.is_active).length, [products]);

  function startCreate() {
    setEditing(null); setForm(initialForm); setError(""); setNotice(""); setFormOpen(true);
  }

  function startEdit(product: Product) {
    const offline = product.prices.find((price) => price.sales_channel === "OFFLINE");
    const grabfood = product.prices.find((price) => price.sales_channel === "GRABFOOD");
    setEditing(product);
    setForm({
      category_id: String(product.category_id), name: product.name, sku: product.sku || "",
      description: product.description || "", offline_status: product.offline_status,
      grabfood_status: product.grabfood_status,
      hot: product.temperature_options?.includes("HOT") || false,
      iced: product.temperature_options?.includes("ICED") || false,
      offline_price: offline ? String(offline.price) : "",
      grabfood_price: grabfood ? String(grabfood.price) : "",
    });
    setError(""); setNotice(""); setFormOpen(true);
  }

  async function save(event: FormEvent<HTMLFormElement>) {
    event.preventDefault(); setSaving(true); setError(""); setNotice("");
    try {
      if (!editing) {
        if (!canCreate) throw new Error("Akun tidak memiliki izin membuat produk.");
        if ((form.offline_status === "AVAILABLE" && !form.offline_price) ||
            (form.grabfood_status === "AVAILABLE" && !form.grabfood_price)) {
          throw new Error("Harga wajib diisi untuk setiap kanal yang tersedia.");
        }
        if (!form.offline_price && !form.grabfood_price) {
          throw new Error("Minimal satu harga kanal penjualan wajib diisi.");
        }
        const prices = [
          ...(form.offline_price ? [{ sales_channel: "OFFLINE", price: Number(form.offline_price) }] : []),
          ...(form.grabfood_price ? [{ sales_channel: "GRABFOOD", price: Number(form.grabfood_price) }] : []),
        ];
        await api<Product>("/owner/products", { method: "POST", body: JSON.stringify({
          category_id: Number(form.category_id), name: form.name.trim(), sku: form.sku.trim() || null,
          description: form.description.trim() || null,
          temperature_options: form.hot || form.iced ? [ ...(form.hot ? ["HOT"] : []), ...(form.iced ? ["ICED"] : []) ] : null,
          offline_status: form.offline_status, grabfood_status: form.grabfood_status, prices,
        }) });
        setNotice("Produk berhasil dibuat.");
      } else {
        const tasks: Promise<unknown>[] = [];
        const coreChanged = Number(form.category_id) !== editing.category_id ||
          form.name.trim() !== editing.name || (form.sku.trim() || null) !== editing.sku ||
          (form.description.trim() || null) !== editing.description ||
          JSON.stringify([...(form.hot ? ["HOT"] : []), ...(form.iced ? ["ICED"] : [])]) !==
          JSON.stringify(editing.temperature_options || []);
        if (coreChanged) {
          if (!canUpdate) throw new Error("Perubahan identitas produk memerlukan izin product.update.");
          tasks.push(api<Product>("/owner/products/" + editing.id, { method: "PUT", body: JSON.stringify({
            category_id: Number(form.category_id), name: form.name.trim(), sku: form.sku.trim() || null,
            description: form.description.trim() || null,
            temperature_options: form.hot || form.iced ? [ ...(form.hot ? ["HOT"] : []), ...(form.iced ? ["ICED"] : []) ] : null,
          }) }));
        }
        const priceChanges = [
          { sales_channel: "OFFLINE" as const, old: editing.prices.find((p) => p.sales_channel === "OFFLINE"), next: form.offline_price, status: form.offline_status },
          { sales_channel: "GRABFOOD" as const, old: editing.prices.find((p) => p.sales_channel === "GRABFOOD"), next: form.grabfood_price, status: form.grabfood_status },
        ].filter((item) => item.next !== "" && (
          Number(item.old?.price) !== Number(item.next) ||
          (item.status === "AVAILABLE" && !item.old?.is_active)
        ));
        if (priceChanges.length) {
          if (!canUpdatePrice) throw new Error("Perubahan harga memerlukan izin product.price.update.");
          // A single API update avoids overlapping writes to the same product.
          tasks.push(api<Product>("/owner/products/" + editing.id, { method: "PUT", body: JSON.stringify({
            prices: priceChanges.map((price) => ({ sales_channel: price.sales_channel, price: Number(price.next) })),
          }) }));
        }
        const statusChanged = form.offline_status !== editing.offline_status || form.grabfood_status !== editing.grabfood_status;
        if (statusChanged) {
          if (!canUpdateStatus) throw new Error("Perubahan ketersediaan memerlukan izin product.status.update.");
          tasks.push(api<Product>("/owner/products/" + editing.id, { method: "PUT", body: JSON.stringify({
            offline_status: form.offline_status, grabfood_status: form.grabfood_status,
          }) }));
        }
        if (tasks.length === 0) throw new Error("Tidak ada perubahan yang perlu disimpan.");
        for (const task of tasks) await task;
        setNotice("Perubahan produk berhasil disimpan.");
      }
      setFormOpen(false); await load(page?.current_page || 1);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan produk.");
    } finally { setSaving(false); }
  }

  async function deleteProduct(product: Product) {
    if (!canDelete) { setError("Akun tidak memiliki izin menghapus produk."); return; }
    if (!window.confirm("Hapus produk " + product.name + "? Produk yang sudah tercatat pada transaksi tetap tersimpan sebagai snapshot.")) return;
    setError(""); setNotice("");
    try {
      await api<Product>("/owner/products/" + product.id, { method: "DELETE" });
      setNotice("Produk berhasil dihapus."); await load(page?.current_page || 1);
    } catch (err) { setError(err instanceof Error ? err.message : "Gagal menghapus produk."); }
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <aside className="fixed inset-y-0 left-0 hidden w-[250px] flex-col bg-[#302016] text-[#fff5e9] lg:flex">
        <div className="border-b border-white/10 px-6 py-7"><h1 className="text-lg font-black">LABOR_STATION</h1><p className="mt-1 text-[10px] tracking-[0.2em] text-[#d8bfa5]">MANAGEMENT SYSTEM</p></div>
        <nav className="space-y-1 px-4 py-6">
          {[["Dashboard","/dashboard"],["Transaksi","/dashboard/transactions"],["Riwayat Transaksi","/dashboard/history"],["Produk","/dashboard/products"],["Inventori","/dashboard/inventory"],["Pengeluaran","/dashboard/expenses"],["Laporan","/dashboard/reports"],["Audit Log","/dashboard/activity"]].map(([label,href]) =>
            <a key={href} href={href} aria-current={href === "/dashboard/products" ? "page" : undefined}
              className={`block rounded-xl px-4 py-3 text-sm transition ${href === "/dashboard/products" ? "bg-[#e6c5a3] font-bold text-[#392619]" : "text-[#ead9c7] hover:bg-white/10"}`}>{label}</a>)}
        </nav>
      </aside>
      <section className="lg:ml-[250px]">
        <header className="flex flex-wrap items-center justify-between gap-3 border-b border-[#e8d9ca] bg-[#fffaf4] px-5 py-5 sm:px-8">
          <div><p className="text-xs uppercase tracking-[0.18em] text-[#92775f]">Katalog & operasional</p><h2 className="mt-1 text-2xl font-black">Manajemen Produk</h2><p className="mt-1 text-sm text-[#92775f]">Kelola identitas, harga, dan ketersediaan per kanal penjualan.</p></div>
          {canCreate && <button type="button" onClick={startCreate} className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white hover:bg-[#69452d]">+ Tambah Produk</button>}
        </header>
        <div className="space-y-5 p-5 sm:p-8">
          {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-800">{error}</div>}
          {notice && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{notice}</div>}
          <div className="grid gap-4 sm:grid-cols-3">
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Produk ditampilkan</p><p className="mt-2 text-2xl font-black">{page?.total ?? 0}</p></div>
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Produk aktif di halaman ini</p><p className="mt-2 text-2xl font-black">{activeCount}</p></div>
            <div className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5"><p className="text-xs text-[#92775f]">Halaman</p><p className="mt-2 text-2xl font-black">{page?.current_page ?? 1} / {page?.last_page ?? 1}</p></div>
          </div>
          <div className="grid gap-3 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-4 md:grid-cols-[1fr_190px_210px]">
            <label className="text-xs font-semibold text-[#775b43]">Cari produk atau SKU<input value={search} onChange={(e) => setSearch(e.target.value)} maxLength={150} placeholder="Nama produk / SKU" className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm outline-none focus:border-[#8c6040]" /></label>
            <label className="text-xs font-semibold text-[#775b43]">Status<select value={status} onChange={(e) => setStatus(e.target.value)} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm"><option value="active">Aktif</option><option value="inactive">Nonaktif</option><option value="all">Semua</option></select></label>
            <label className="text-xs font-semibold text-[#775b43]">Kategori<select value={categoryId} onChange={(e) => setCategoryId(e.target.value)} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 text-sm"><option value="">Semua kategori</option>{categories.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}</select></label>
          </div>
          <div className="overflow-hidden rounded-2xl border border-[#eadccf] bg-[#fffaf4]">
            <div className="flex items-center justify-between border-b border-[#eadccf] px-5 py-4"><h3 className="font-bold">Daftar Produk</h3><button onClick={() => void load(page?.current_page || 1)} className="text-sm font-semibold text-[#69452d] hover:underline">Muat ulang</button></div>
            {loading ? <p className="p-10 text-center text-sm text-[#92775f]">Memuat produk...</p> : products.length === 0 ? <p className="p-10 text-center text-sm text-[#92775f]">Tidak ada produk yang cocok dengan filter.</p> :
              <div className="overflow-x-auto"><table className="w-full min-w-[820px] text-left text-sm"><thead className="bg-[#f2e7da] text-xs uppercase text-[#775b43]"><tr><th className="px-5 py-3">Produk</th><th className="px-5 py-3">Kategori</th><th className="px-5 py-3">Offline</th><th className="px-5 py-3">GrabFood</th><th className="px-5 py-3">Status</th><th className="px-5 py-3 text-right">Aksi</th></tr></thead>
                <tbody>{products.map((product) => <tr key={product.id} className="border-t border-[#eee1d4] hover:bg-[#fffdf9]"><td className="px-5 py-4"><p className="font-bold">{product.name}</p><p className="mt-1 text-xs text-[#92775f]">{product.sku || "Tanpa SKU"}</p></td><td className="px-5 py-4">{product.category?.name || "—"}</td><td className="px-5 py-4"><p className="font-semibold">{rupiah(product.prices.find((p) => p.sales_channel === "OFFLINE")?.price || 0)}</p><p className="mt-1 text-xs text-[#92775f]">{statusLabel(product.offline_status)}</p></td><td className="px-5 py-4"><p className="font-semibold">{rupiah(product.prices.find((p) => p.sales_channel === "GRABFOOD")?.price || 0)}</p><p className="mt-1 text-xs text-[#92775f]">{statusLabel(product.grabfood_status)}</p></td><td className="px-5 py-4"><span className={`rounded-full px-3 py-1 text-xs font-bold ${product.is_active ? "bg-emerald-100 text-emerald-800" : "bg-stone-200 text-stone-700"}`}>{product.is_active ? "Aktif" : "Nonaktif"}</span></td><td className="px-5 py-4 text-right"><div className="flex justify-end gap-2">{(canUpdate || canUpdatePrice || canUpdateStatus) && <button onClick={() => startEdit(product)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 text-xs font-semibold hover:bg-[#f5eee6]">Edit</button>}{canDelete && <button onClick={() => void deleteProduct(product)} className="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700 hover:bg-red-50">Hapus</button>}</div></td></tr>)}</tbody>
              </table></div>}
            <footer className="flex items-center justify-between border-t border-[#eadccf] px-5 py-4 text-sm"><span className="text-[#92775f]">Total {page?.total ?? 0} produk</span><div className="flex gap-2"><button disabled={!page || page.current_page <= 1 || loading} onClick={() => void load((page?.current_page || 1)-1)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 disabled:opacity-40">Sebelumnya</button><button disabled={!page || page.current_page >= page.last_page || loading} onClick={() => void load((page?.current_page || 1)+1)} className="rounded-lg border border-[#d9c5b1] px-3 py-2 disabled:opacity-40">Berikutnya</button></div></footer>
          </div>
        </div>
      </section>
      {formOpen && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3 sm:p-6"><section role="dialog" aria-modal="true" aria-labelledby="product-form-title" className="max-h-[94vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-[#fffaf4] shadow-2xl">
        <header className="sticky top-0 flex items-center justify-between border-b border-[#eadccf] bg-[#fffaf4] px-5 py-4"><div><h3 id="product-form-title" className="text-lg font-black">{editing ? "Edit Produk" : "Tambah Produk"}</h3><p className="mt-1 text-xs text-[#92775f]">Perubahan tiap bidang divalidasi oleh server sesuai izin akun.</p></div><button onClick={() => setFormOpen(false)} aria-label="Tutup formulir" className="rounded-lg px-3 py-2 text-xl hover:bg-[#f2e7da]">×</button></header>
        <form onSubmit={save} className="space-y-4 p-5">
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-semibold">Nama produk<input required maxLength={150} value={form.name} onChange={(e) => setForm({...form,name:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
            <label className="text-sm font-semibold">Kategori<select required value={form.category_id} onChange={(e) => setForm({...form,category_id:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal"><option value="">Pilih kategori</option>{categories.filter((c) => c.is_active !== false).map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}</select></label>
            <label className="text-sm font-semibold">SKU (opsional)<input maxLength={50} value={form.sku} onChange={(e) => setForm({...form,sku:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
            <label className="text-sm font-semibold">Harga Offline<input type="number" min="1" step="1" value={form.offline_price} onChange={(e) => setForm({...form,offline_price:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
            <label className="text-sm font-semibold">Harga GrabFood<input type="number" min="1" step="1" value={form.grabfood_price} onChange={(e) => setForm({...form,grabfood_price:e.target.value})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
            <label className="text-sm font-semibold">Status Offline<select value={form.offline_status} onChange={(e) => setForm({...form,offline_status:e.target.value as ProductForm["offline_status"]})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal"><option value="AVAILABLE">Tersedia</option><option value="UNAVAILABLE">Tidak tersedia</option></select></label>
            <label className="text-sm font-semibold">Status GrabFood<select value={form.grabfood_status} onChange={(e) => setForm({...form,grabfood_status:e.target.value as ProductForm["grabfood_status"]})} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal"><option value="AVAILABLE">Tersedia</option><option value="UNAVAILABLE">Tidak tersedia</option></select></label>
          </div>
          <label className="block text-sm font-semibold">Deskripsi<textarea maxLength={5000} value={form.description} onChange={(e) => setForm({...form,description:e.target.value})} rows={3} className="mt-2 w-full rounded-xl border border-[#e3d2c0] bg-white px-3 py-3 font-normal" /></label>
          <fieldset className="rounded-xl border border-[#eadccf] p-4"><legend className="px-2 text-sm font-semibold">Pilihan suhu</legend><div className="flex gap-6 text-sm"><label className="flex items-center gap-2"><input type="checkbox" checked={form.hot} onChange={(e) => setForm({...form,hot:e.target.checked})} />Hot</label><label className="flex items-center gap-2"><input type="checkbox" checked={form.iced} onChange={(e) => setForm({...form,iced:e.target.checked})} />Iced</label></div></fieldset>
          {error && <p role="alert" className="rounded-lg bg-red-50 p-3 text-sm text-red-800">{error}</p>}
          <footer className="flex justify-end gap-3 border-t border-[#eadccf] pt-4"><button type="button" onClick={() => setFormOpen(false)} className="rounded-xl border border-[#d9c5b1] px-4 py-3 text-sm font-semibold">Batal</button><button disabled={saving} type="submit" className="rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{saving ? "Menyimpan..." : "Simpan Produk"}</button></footer>
        </form>
      </section></div>}
    </main>
  );
}
