"use client";

import { FormEvent, useCallback, useEffect, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type Status = "DRAFT" | "APPROVED" | "PARTIALLY_RECEIVED" | "RECEIVED" | "CANCELLED";
type SupplierOption = { id: number; name: string };
type IngredientOption = { id: number; name: string; unit: string };
type OrderItem = {
  id: number;
  ingredient_id: number;
  ingredient_name: string;
  unit: string;
  ordered_quantity: string;
  received_quantity: string;
  remaining_quantity: string;
  unit_cost?: string;
  line_total?: string;
};
type PurchaseOrder = {
  id: number;
  po_number: string;
  supplier: { id: number; name: string } | null;
  supplier_id: number;
  status: Status;
  ordered_at: string;
  expected_at: string | null;
  subtotal?: string;
  notes: string | null;
  items_count: number;
  stock_receipts_count: number;
  items?: OrderItem[];
  created_by?: { id: number; name: string } | null;
  approved_by?: { id: number; name: string } | null;
  cancelled_by?: { id: number; name: string } | null;
  approved_at?: string | null;
  cancelled_at?: string | null;
};

type FormItem = { ingredient_id: string; quantity: string; unit_cost: string };
type ReceiveItem = {
  purchase_order_item_id: number;
  ingredient_name: string;
  unit: string;
  remaining_quantity: string;
  quantity: string;
};
type ReceiveForm = {
  supplier_invoice_number: string;
  received_at: string;
  notes: string;
  items: ReceiveItem[];
};
type OrderForm = {
  supplier_id: string;
  ordered_at: string;
  expected_at: string;
  notes: string;
  items: FormItem[];
};
type ApiResult<T> = { data?: T; message?: string; errors?: Record<string, string[]> };
type Paginated<T> = { data: T[]; total: number; current_page: number; last_page: number };

const rupiah = (value: string | number) =>
  new Intl.NumberFormat("id-ID", { style: "currency", currency: "IDR", maximumFractionDigits: 0 }).format(Number(value || 0));
const emptyItem = (): FormItem => ({ ingredient_id: "", quantity: "1.000", unit_cost: "0.00" });
const emptyForm = (): OrderForm => ({
  supplier_id: "",
  ordered_at: "",
  expected_at: "",
  notes: "",
  items: [emptyItem()],
});
const localDateValue = () => {
  const now = new Date();
  return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};
const localDateTimeValue = () => {
  const now = new Date();
  return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
};
const statusLabel: Record<Status, string> = {
  DRAFT: "Draft",
  APPROVED: "Disetujui",
  PARTIALLY_RECEIVED: "Diterima Sebagian",
  RECEIVED: "Diterima Lengkap",
  CANCELLED: "Dibatalkan",
};
const statusStyle: Record<Status, string> = {
  DRAFT: "bg-amber-100 text-amber-800",
  APPROVED: "bg-sky-100 text-sky-800",
  PARTIALLY_RECEIVED: "bg-violet-100 text-violet-800",
  RECEIVED: "bg-emerald-100 text-emerald-800",
  CANCELLED: "bg-stone-200 text-stone-700",
};

function errorMessage(payload: ApiResult<unknown>, fallback: string) {
  return Object.values(payload.errors || {}).flat()[0] || payload.message || fallback;
}

export default function PurchaseOrdersPage() {
  const [orders, setOrders] = useState<PurchaseOrder[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierOption[]>([]);
  const [ingredients, setIngredients] = useState<IngredientOption[]>([]);
  const [canManage, setCanManage] = useState(false);
  const [canApprove, setCanApprove] = useState(false);
  const [canReceive, setCanReceive] = useState(false);
  const canViewCosts = canManage || canApprove;
  const [searchInput, setSearchInput] = useState("");
  const [search, setSearch] = useState("");
  const [status, setStatus] = useState<Status | "all">("all");
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");
  const [formOpen, setFormOpen] = useState(false);
  const [idempotencyKey, setIdempotencyKey] = useState("");
  const [editingId, setEditingId] = useState<number | null>(null);
  const [form, setForm] = useState<OrderForm>(emptyForm());
  const [selected, setSelected] = useState<PurchaseOrder | null>(null);
  const [receiveOpen, setReceiveOpen] = useState(false);
  const [receiveSaving, setReceiveSaving] = useState(false);
  const [receiveIdempotencyKey, setReceiveIdempotencyKey] = useState("");
  const [receiveForm, setReceiveForm] = useState<ReceiveForm>({
    supplier_invoice_number: "",
    received_at: "",
    notes: "",
    items: [],
  });

  const loadOrders = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params = new URLSearchParams({
        search,
        status,
        per_page: "20",
        page: String(page),
      });
      const response = await apiRequest(`/purchase-orders?${params.toString()}`);
      if (response.status === 401) {
        window.location.replace("/");
        return;
      }
      const payload = (await response.json()) as ApiResult<Paginated<PurchaseOrder>>;
      if (!response.ok || !payload.data) throw new Error(errorMessage(payload, "Gagal memuat purchase order."));
      setOrders(payload.data.data || []);
      setTotal(payload.data.total || 0);
      setLastPage(payload.data.last_page || 1);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat purchase order.");
    } finally {
      setLoading(false);
    }
  }, [search, status, page]);

  useEffect(() => {
    let active = true;
    async function initialize() {
      try {
        const meResponse = await apiRequest("/me");
        if (meResponse.status === 401 || !meResponse.ok) {
          window.location.replace("/");
          return;
        }
        const me = await meResponse.json();
        const user = me.user ?? me;
        const permissions: string[] = user.permissions || [];
        const owner = user.role === "owner";
        const canView = owner || permissions.includes("purchase_order.view") || permissions.includes("purchase_order.manage") || permissions.includes("purchase_order.approve");
        if (!canView) {
          if (active) {
            setError("Akun ini tidak memiliki izin melihat purchase order.");
            setLoading(false);
          }
          return;
        }

        const lookupsResponse = await apiRequest("/purchase-orders/lookups");
        if (!lookupsResponse.ok) {
          const payload = (await lookupsResponse.json()) as ApiResult<unknown>;
          throw new Error(errorMessage(payload, "Gagal memuat referensi pemasok dan bahan baku."));
        }
        const lookupPayload = await lookupsResponse.json().catch(() => null);
        if (active) {
          setSuppliers(lookupPayload?.data?.suppliers || []);
          setIngredients(lookupPayload?.data?.ingredients || []);
          setCanManage(owner || permissions.includes("purchase_order.manage"));
          setCanApprove(owner || permissions.includes("purchase_order.approve"));
          setCanReceive(owner || permissions.includes("inventory.stock.manage"));
          void loadOrders();
        }
      } catch (cause) {
        if (active) {
          setError(cause instanceof Error ? cause.message : "Gagal memuat halaman purchase order.");
          setLoading(false);
        }
      }
    }
    void initialize();
    return () => { active = false; };
  }, [loadOrders]);

  const openCreate = () => {
    setEditingId(null);
    setIdempotencyKey(window.crypto.randomUUID());
    setForm({ ...emptyForm(), ordered_at: localDateValue() });
    setFormOpen(true);
    setError("");
    setSuccess("");
  };

  const openEdit = async (order: PurchaseOrder) => {
    setError("");
    try {
      const response = await apiRequest(`/purchase-orders/${order.id}`);
      const payload = (await response.json()) as ApiResult<PurchaseOrder>;
      if (!response.ok || !payload.data) throw new Error(errorMessage(payload, "Gagal memuat draft."));
      const item = payload.data;
      setEditingId(item.id);
      setIdempotencyKey("");
      setForm({
        supplier_id: String(item.supplier_id),
        ordered_at: item.ordered_at,
        expected_at: item.expected_at || "",
        notes: item.notes || "",
        items: (item.items || []).map((line) => ({
          ingredient_id: String(line.ingredient_id),
          quantity: line.ordered_quantity,
          unit_cost: line.unit_cost ?? "0.00",
        })),
      });
      setFormOpen(true);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat draft.");
    }
  };

  const saveOrder = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");
    try {
      const payloadBody = {
        ...(editingId ? {} : { idempotency_key: idempotencyKey }),
        supplier_id: Number(form.supplier_id),
        ordered_at: form.ordered_at,
        expected_at: form.expected_at || null,
        notes: form.notes.trim() || null,
        items: form.items.map((item) => ({
          ingredient_id: Number(item.ingredient_id),
          quantity: item.quantity,
          unit_cost: item.unit_cost ?? "0.00",
        })),
      };
      const response = await apiRequest(
        editingId ? `/purchase-orders/${editingId}` : "/purchase-orders",
        {
          method: editingId ? "PUT" : "POST",
          body: JSON.stringify(payloadBody),
        }
      );
      const payload = (await response.json()) as ApiResult<PurchaseOrder>;
      if (!response.ok) throw new Error(errorMessage(payload, "Gagal menyimpan purchase order."));
      setFormOpen(false);
      setIdempotencyKey("");
      setSuccess(editingId ? "Draft purchase order berhasil diperbarui." : "Purchase order berhasil dibuat sebagai draft.");
      setPage(1);
      await loadOrders();
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal menyimpan purchase order.");
    } finally {
      setSaving(false);
    }
  };

  const showDetail = async (order: PurchaseOrder) => {
    try {
      const response = await apiRequest(`/purchase-orders/${order.id}`);
      const payload = (await response.json()) as ApiResult<PurchaseOrder>;
      if (!response.ok || !payload.data) throw new Error(errorMessage(payload, "Gagal memuat detail."));
      setSelected(payload.data);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail.");
    }
  };

  const openReceive = (order: PurchaseOrder) => {
    const remainingItems = (order.items || []).filter(
      (item) => Number(item.remaining_quantity) > 0
    );
    if (remainingItems.length === 0) {
      setError("Semua item purchase order ini sudah diterima.");
      return;
    }

    setReceiveForm({
      supplier_invoice_number: "",
      received_at: localDateTimeValue(),
      notes: "",
      items: remainingItems.map((item) => ({
        purchase_order_item_id: item.id,
        ingredient_name: item.ingredient_name,
        unit: item.unit,
        remaining_quantity: item.remaining_quantity,
        quantity: "",
      })),
    });
    setReceiveIdempotencyKey(window.crypto.randomUUID());
    setReceiveOpen(true);
    setError("");
    setSuccess("");
  };

  const updateReceiveField = (patch: Partial<Omit<ReceiveForm, "items">>) => {
    setReceiveForm((current) => ({ ...current, ...patch }));
    setReceiveIdempotencyKey(window.crypto.randomUUID());
  };

  const updateReceiveItem = (itemId: number, quantity: string) => {
    setReceiveForm((current) => ({
      ...current,
      items: current.items.map((item) =>
        item.purchase_order_item_id === itemId ? { ...item, quantity } : item
      ),
    }));
    setReceiveIdempotencyKey(window.crypto.randomUUID());
  };

  const submitReceipt = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (!selected) return;

    const items = receiveForm.items
      .filter((item) => item.quantity.trim() !== "")
      .map((item) => ({
        purchase_order_item_id: item.purchase_order_item_id,
        quantity: item.quantity.trim(),
      }));

    if (items.length === 0) {
      setError("Masukkan kuantitas minimal untuk satu item penerimaan.");
      return;
    }

    for (const item of items) {
      const source = receiveForm.items.find(
        (entry) => entry.purchase_order_item_id === item.purchase_order_item_id
      );
      const quantity = Number(item.quantity);
      const remaining = Number(source?.remaining_quantity || 0);
      if (!Number.isFinite(quantity) || quantity <= 0 || quantity > remaining) {
        setError("Kuantitas penerimaan harus lebih besar dari nol dan tidak boleh melebihi sisa pesanan.");
        return;
      }
    }

    setReceiveSaving(true);
    setError("");
    setSuccess("");
    try {
      const response = await apiRequest("/inventory/receipts", {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: receiveIdempotencyKey,
          purchase_order_id: selected.id,
          supplier_invoice_number: receiveForm.supplier_invoice_number.trim() || null,
          received_at: receiveForm.received_at,
          notes: receiveForm.notes.trim() || null,
          items,
        }),
      });
      const payload = (await response.json()) as ApiResult<unknown>;
      if (!response.ok) {
        throw new Error(errorMessage(payload, "Gagal mencatat penerimaan stok."));
      }

      setReceiveOpen(false);
      setReceiveIdempotencyKey("");
      setSuccess("Penerimaan stok berhasil dicatat dan saldo inventaris diperbarui.");
      void loadOrders();

      try {
        const detailResponse = await apiRequest(`/purchase-orders/${selected.id}`);
        const detailPayload = (await detailResponse.json()) as ApiResult<PurchaseOrder>;
        if (detailResponse.ok && detailPayload.data) {
          setSelected(detailPayload.data);
        } else {
          setError("Penerimaan tersimpan, tetapi detail purchase order belum dapat diperbarui. Muat ulang halaman untuk melihat saldo terbaru.");
        }
      } catch {
        setError("Penerimaan tersimpan, tetapi detail purchase order belum dapat diperbarui. Muat ulang halaman untuk melihat saldo terbaru.");
      }
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal mencatat penerimaan stok.");
    } finally {
      setReceiveSaving(false);
    }
  };

  const performAction = async (order: PurchaseOrder, action: "approve" | "cancel") => {
    const prompt = action === "approve"
      ? `Setujui purchase order ${order.po_number}?`
      : `Batalkan purchase order ${order.po_number}? Riwayat penerimaan yang sudah terjadi tetap tersimpan.`;
    if (!window.confirm(prompt)) return;

    setError("");
    setSuccess("");
    try {
      const response = await apiRequest(`/purchase-orders/${order.id}/${action}`, {
        method: "PATCH",
        body: JSON.stringify({}),
      });
      const payload = (await response.json()) as ApiResult<PurchaseOrder>;
      if (!response.ok) throw new Error(errorMessage(payload, "Gagal memproses purchase order."));
      setSuccess(action === "approve" ? "Purchase order berhasil disetujui." : "Purchase order berhasil dibatalkan.");
      await loadOrders();
      if (selected?.id === order.id) setSelected(payload.data || null);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Gagal memproses purchase order.");
    }
  };

  const updateItem = (index: number, patch: Partial<FormItem>) => {
    setForm((current) => ({
      ...current,
      items: current.items.map((item, itemIndex) => itemIndex === index ? { ...item, ...patch } : item),
    }));
  };

  const usedIngredientIds = form.items.map((item) => item.ingredient_id).filter(Boolean);

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-[1450px] space-y-7 p-4 sm:p-7 lg:p-9">
        <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">Procurement / Purchase Control</p>
            <h1 className="mt-2 text-3xl font-black sm:text-4xl">Purchase Order</h1>
            <p className="mt-2 max-w-2xl text-sm leading-6 text-[#92775f]">
              Rencanakan pembelian bahan baku, minta persetujuan, dan pantau penerimaan parsial hingga lengkap.
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href="/dashboard/suppliers" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">Pemasok</Link>
            <Link href="/dashboard/stock-receipts" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">Penerimaan Stok</Link>
          </div>
        </header>

        {error && <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">{error}</div>}
        {success && <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800">{success}</div>}

        <section className="rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
          <div className="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Purchase Register</p>
              <h2 className="mt-1 text-xl font-black">Daftar pesanan pembelian</h2>
              <p className="mt-1 text-sm text-[#92775f]">{total} dokumen tercatat</p>
            </div>
            {canManage && <button type="button" onClick={openCreate} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white hover:bg-[#543923]">+ Buat Purchase Order</button>}
          </div>

          <div className="mt-6 grid gap-3 sm:grid-cols-[1fr_220px_auto]">
            <label className="text-sm font-semibold">Cari PO atau pemasok
              <input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} onKeyDown={(event) => { if (event.key === "Enter") { setPage(1); setSearch(searchInput); } }} placeholder="PO-... / nama pemasok" className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]" />
            </label>
            <label className="text-sm font-semibold">Status
              <select value={status} onChange={(event) => { setPage(1); setStatus(event.target.value as typeof status); }} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3 outline-none focus:border-[#9b795b]">
                <option value="all">Semua status</option>
                <option value="DRAFT">Draft</option>
                <option value="APPROVED">Disetujui</option>
                <option value="PARTIALLY_RECEIVED">Diterima sebagian</option>
                <option value="RECEIVED">Diterima lengkap</option>
                <option value="CANCELLED">Dibatalkan</option>
              </select>
            </label>
            <button type="button" disabled={loading} onClick={() => { setPage(1); setSearch(searchInput); }} className="self-end rounded-xl border border-[#ddc9b5] px-4 py-3 text-sm font-semibold text-[#69452d] disabled:opacity-50">Cari</button>
          </div>

          <div className="mt-6 overflow-x-auto">
            <table className="w-full min-w-[820px] text-left text-sm">
              <thead><tr className="border-b border-[#eadccf] text-xs uppercase tracking-wide text-[#92775f]">
                <th className="px-3 py-3">Nomor PO</th><th className="px-3 py-3">Pemasok</th><th className="px-3 py-3">Tanggal</th><th className="px-3 py-3 text-center">Item</th>{canViewCosts && <th className="px-3 py-3 text-right">Nilai</th>}<th className="px-3 py-3">Status</th><th className="px-3 py-3 text-right">Aksi</th>
              </tr></thead>
              <tbody>
                {loading ? <tr><td colSpan={canViewCosts ? 7 : 6} className="px-3 py-12 text-center text-[#92775f]">Memuat purchase order...</td></tr>
                : orders.length === 0 ? <tr><td colSpan={canViewCosts ? 7 : 6} className="px-3 py-12 text-center text-[#92775f]">Belum ada purchase order yang cocok.</td></tr>
                : orders.map((order) => <tr key={order.id} className="border-b border-[#f0e5da] last:border-0">
                  <td className="px-3 py-4"><p className="font-black tracking-wide text-[#543923]">{order.po_number}</p><p className="mt-1 text-xs text-[#92775f]">PO #{order.id}</p></td>
                  <td className="px-3 py-4 font-semibold">{order.supplier?.name || "—"}</td>
                  <td className="px-3 py-4"><p>{new Date(order.ordered_at).toLocaleDateString("id-ID")}</p><p className="mt-1 text-xs text-[#92775f]">Target: {order.expected_at ? new Date(order.expected_at).toLocaleDateString("id-ID") : "—"}</p></td>
                  <td className="px-3 py-4 text-center">{order.items_count}</td>
                  {canViewCosts && <td className="px-3 py-4 text-right font-bold">{order.subtotal ? rupiah(order.subtotal) : "—"}</td>}
                  <td className="px-3 py-4"><span className={`rounded-full px-2.5 py-1 text-xs font-bold ${statusStyle[order.status]}`}>{statusLabel[order.status]}</span></td>
                  <td className="px-3 py-4 text-right"><div className="flex justify-end gap-2">
                    <button type="button" onClick={() => void showDetail(order)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d]">Detail</button>
                    {canManage && order.status === "DRAFT" && <button type="button" onClick={() => void openEdit(order)} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d]">Edit</button>}
                    {canApprove && order.status === "DRAFT" && <button type="button" onClick={() => void performAction(order, "approve")} className="rounded-lg bg-[#69452d] px-3 py-2 text-xs font-bold text-white">Setujui</button>}
                    {canManage && ["DRAFT", "APPROVED", "PARTIALLY_RECEIVED"].includes(order.status) && <button type="button" onClick={() => void performAction(order, "cancel")} className="rounded-lg border border-red-200 px-3 py-2 text-xs font-semibold text-red-700">Batalkan</button>}
                  </div></td>
                </tr>)}
              </tbody>
            </table>
          </div>

          <div className="mt-4 flex flex-wrap items-center justify-between gap-3">
            <p className="text-xs text-[#a18b77]">Menampilkan {orders.length} dari {total} purchase order.</p>
            <div className="flex items-center gap-2">
              <button type="button" disabled={page <= 1 || loading} onClick={() => setPage((current) => Math.max(1, current - 1))} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40">Sebelumnya</button>
              <span className="text-xs font-semibold text-[#80664e]">{page} / {lastPage}</span>
              <button type="button" disabled={page >= lastPage || loading} onClick={() => setPage((current) => Math.min(lastPage, current + 1))} className="rounded-lg border border-[#ddc9b5] px-3 py-2 text-xs font-semibold text-[#69452d] disabled:opacity-40">Berikutnya</button>
            </div>
          </div>
        </section>

        {formOpen && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
          <section role="dialog" aria-modal="true" aria-labelledby="po-form-title" className="max-h-[95vh] w-full max-w-4xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-2xl">
            <div className="flex items-start justify-between border-b border-[#eadccf] p-5 sm:p-6">
              <div><p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Procurement Document</p><h2 id="po-form-title" className="mt-1 text-xl font-black">{editingId ? "Edit Draft Purchase Order" : "Buat Purchase Order"}</h2></div>
              <button type="button" onClick={() => setFormOpen(false)} disabled={saving} aria-label="Tutup formulir" className="rounded-lg px-3 py-1 text-2xl text-[#92775f]">×</button>
            </div>
            <form onSubmit={saveOrder} className="space-y-6 p-5 sm:p-6">
              <div className="grid gap-4 sm:grid-cols-3">
                <label className="text-sm font-semibold sm:col-span-3">Pemasok *
                  <select required value={form.supplier_id} onChange={(event) => setForm((current) => ({ ...current, supplier_id: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3">
                    <option value="">Pilih pemasok aktif</option>
                    {suppliers.map((supplier) => <option key={supplier.id} value={supplier.id}>{supplier.name}</option>)}
                  </select>
                </label>
                <label className="text-sm font-semibold">Tanggal pesanan *
                  <input required type="date" value={form.ordered_at} onChange={(event) => setForm((current) => ({ ...current, ordered_at: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" />
                </label>
                <label className="text-sm font-semibold sm:col-span-2">Estimasi tiba
                  <input type="date" min={form.ordered_at} value={form.expected_at} onChange={(event) => setForm((current) => ({ ...current, expected_at: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" />
                </label>
              </div>

              <div className="rounded-2xl border border-[#eadccf] bg-[#fbf5ee] p-4">
                <div className="flex items-center justify-between gap-3"><div><h3 className="font-black">Rincian bahan baku</h3><p className="mt-1 text-xs text-[#92775f]">Harga dan kuantitas disimpan sebagai snapshot saat draft dibuat.</p></div><button type="button" onClick={() => setForm((current) => ({ ...current, items: [...current.items, emptyItem()] }))} className="rounded-lg border border-[#ddc9b5] bg-white px-3 py-2 text-xs font-bold text-[#69452d]">+ Tambah item</button></div>
                <div className="mt-4 space-y-3">
                  {form.items.map((item, index) => {
                    const ingredient = ingredients.find((entry) => String(entry.id) === item.ingredient_id);
                    return <div key={index} className="grid gap-3 rounded-xl border border-[#eadccf] bg-white p-3 sm:grid-cols-[minmax(0,1fr)_140px_160px_40px]">
                      <label className="text-xs font-semibold text-[#80664e]">Bahan baku *
                        <select required value={item.ingredient_id} onChange={(event) => updateItem(index, { ingredient_id: event.target.value })} className="mt-1 w-full rounded-lg border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm text-[#392619]">
                          <option value="">Pilih bahan</option>
                          {ingredients.filter((entry) => !usedIngredientIds.includes(String(entry.id)) || String(entry.id) === item.ingredient_id).map((entry) => <option key={entry.id} value={entry.id}>{entry.name} ({entry.unit})</option>)}
                        </select>
                      </label>
                      <label className="text-xs font-semibold text-[#80664e]">Kuantitas *
                        <input required inputMode="decimal" pattern="\d+(\.\d{1,3})?" value={item.quantity} onChange={(event) => updateItem(index, { quantity: event.target.value })} className="mt-1 w-full rounded-lg border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm text-[#392619]" />
                      </label>
                      <label className="text-xs font-semibold text-[#80664e]">Harga / satuan *
                        <input required inputMode="decimal" pattern="\d+(\.\d{1,2})?" value={item.unit_cost} onChange={(event) => updateItem(index, { unit_cost: event.target.value })} className="mt-1 w-full rounded-lg border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm text-[#392619]" />
                      </label>
                      <button type="button" disabled={form.items.length === 1} onClick={() => setForm((current) => ({ ...current, items: current.items.filter((_, itemIndex) => itemIndex !== index) }))} aria-label={`Hapus item ${index + 1}`} className="mt-5 h-10 rounded-lg border border-red-200 text-lg text-red-700 disabled:opacity-30">×</button>
                      {ingredient && <p className="sm:col-span-4 text-right text-xs text-[#92775f]">Subtotal item: {rupiah(String((Number(item.quantity) * Number(item.unit_cost)).toFixed(2)))}</p>}
                    </div>;
                  })}
                </div>
              </div>

              <label className="block text-sm font-semibold">Catatan
                <textarea rows={3} maxLength={2000} value={form.notes} onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Catatan pengadaan atau kesepakatan pemasok" />
              </label>
              <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:flex-row sm:justify-end">
                <button type="button" onClick={() => setFormOpen(false)} disabled={saving} className="rounded-xl border border-[#ddc9b5] px-5 py-3 text-sm font-semibold text-[#69452d]">Batal</button>
                <button type="submit" disabled={saving || !suppliers.length || !ingredients.length} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{saving ? "Menyimpan..." : editingId ? "Simpan Draft" : "Buat Draft Purchase Order"}</button>
              </div>
            </form>
          </section>
        </div>}

        {receiveOpen && selected && <div className="fixed inset-0 z-[60] flex items-center justify-center bg-black/50 p-4">
          <section role="dialog" aria-modal="true" aria-labelledby="po-receive-title" className="max-h-[95vh] w-full max-w-3xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] shadow-2xl">
            <div className="flex items-start justify-between border-b border-[#eadccf] p-5 sm:p-6">
              <div>
                <p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Stock Receiving</p>
                <h2 id="po-receive-title" className="mt-1 text-xl font-black">Penerimaan {selected.po_number}</h2>
                <p className="mt-1 text-sm text-[#92775f]">{selected.supplier?.name}</p>
              </div>
              <button type="button" onClick={() => setReceiveOpen(false)} disabled={receiveSaving} aria-label="Tutup penerimaan" className="rounded-lg px-3 py-1 text-2xl text-[#92775f]">×</button>
            </div>
            <form onSubmit={submitReceipt} className="space-y-5 p-5 sm:p-6">
              <div className="grid gap-4 sm:grid-cols-2">
                <label className="text-sm font-semibold">Nomor faktur pemasok
                  <input maxLength={100} value={receiveForm.supplier_invoice_number} onChange={(event) => updateReceiveField({ supplier_invoice_number: event.target.value })} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Opsional" />
                </label>
                <label className="text-sm font-semibold">Waktu penerimaan *
                  <input required type="datetime-local" value={receiveForm.received_at} onChange={(event) => updateReceiveField({ received_at: event.target.value })} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" />
                </label>
              </div>

              <div className="space-y-3">
                <div>
                  <h3 className="font-black">Item yang diterima</h3>
                  <p className="mt-1 text-xs text-[#92775f]">Kosongkan kuantitas untuk item yang belum dikirim. Nilai tidak boleh melebihi sisa pesanan.</p>
                </div>
                {receiveForm.items.map((item) => (
                  <div key={item.purchase_order_item_id} className="grid gap-3 rounded-xl border border-[#eadccf] bg-white p-3 sm:grid-cols-[minmax(0,1fr)_170px] sm:items-center">
                    <div>
                      <p className="font-bold">{item.ingredient_name}</p>
                      <p className="mt-1 text-xs text-[#92775f]">Sisa: {item.remaining_quantity} {item.unit}</p>
                    </div>
                    <label className="text-xs font-semibold text-[#80664e]">Diterima ({item.unit})
                      <input type="number" min="0.001" max={item.remaining_quantity} step="0.001" inputMode="decimal" value={item.quantity} onChange={(event) => updateReceiveItem(item.purchase_order_item_id, event.target.value)} className="mt-1 w-full rounded-lg border border-[#ddc9b5] bg-white px-3 py-2.5 text-sm text-[#392619]" placeholder="0.000" />
                    </label>
                  </div>
                ))}
              </div>

              <label className="block text-sm font-semibold">Catatan penerimaan
                <textarea rows={3} maxLength={2000} value={receiveForm.notes} onChange={(event) => updateReceiveField({ notes: event.target.value })} className="mt-2 w-full rounded-xl border border-[#ddc9b5] bg-white px-3 py-3" placeholder="Kondisi barang atau catatan pemeriksaan" />
              </label>

              <div className="flex flex-col-reverse gap-2 border-t border-[#eadccf] pt-4 sm:flex-row sm:justify-end">
                <button type="button" onClick={() => setReceiveOpen(false)} disabled={receiveSaving} className="rounded-xl border border-[#ddc9b5] px-5 py-3 text-sm font-semibold text-[#69452d]">Batal</button>
                <button type="submit" disabled={receiveSaving} className="rounded-xl bg-[#69452d] px-5 py-3 text-sm font-bold text-white disabled:opacity-50">{receiveSaving ? "Mencatat..." : "Simpan Penerimaan"}</button>
              </div>
            </form>
          </section>
        </div>}

        {selected && <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" onClick={() => setSelected(null)}>
          <section role="dialog" aria-modal="true" aria-labelledby="po-detail-title" onClick={(event) => event.stopPropagation()} className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-3xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-2xl sm:p-7">
            <div className="flex items-start justify-between gap-4"><div><p className="text-xs font-bold uppercase tracking-wide text-[#9b795b]">Purchase Order Detail</p><h2 id="po-detail-title" className="mt-1 text-2xl font-black">{selected.po_number}</h2><p className="mt-1 text-sm text-[#92775f]">{selected.supplier?.name}</p></div><button type="button" onClick={() => setSelected(null)} aria-label="Tutup detail" className="rounded-lg px-3 py-1 text-2xl text-[#92775f]">×</button></div>
            <div className="mt-5 grid gap-3 sm:grid-cols-3">
              <div className="rounded-xl bg-[#f7efe6] p-3"><p className="text-xs text-[#92775f]">Status</p><p className="mt-1 font-black">{statusLabel[selected.status]}</p></div>
              <div className="rounded-xl bg-[#f7efe6] p-3"><p className="text-xs text-[#92775f]">Tanggal pesanan</p><p className="mt-1 font-black">{new Date(selected.ordered_at).toLocaleDateString("id-ID")}</p></div>
              {canViewCosts && <div className="rounded-xl bg-[#f7efe6] p-3"><p className="text-xs text-[#92775f]">Total pesanan</p><p className="mt-1 font-black">{selected.subtotal ? rupiah(selected.subtotal) : "—"}</p></div>}
            </div>
            <div className="mt-5 overflow-x-auto">
              <table className="w-full min-w-[600px] text-left text-sm">
                <thead><tr className="border-b border-[#eadccf] text-xs uppercase text-[#92775f]"><th className="py-3">Bahan baku</th><th className="py-3 text-right">Pesan</th><th className="py-3 text-right">Diterima</th><th className="py-3 text-right">Sisa</th>{canViewCosts && <th className="py-3 text-right">Harga</th>}</tr></thead>
                <tbody>{(selected.items || []).map((item) => <tr key={item.id} className="border-b border-[#f0e5da]"><td className="py-3 font-semibold">{item.ingredient_name}<p className="text-xs text-[#92775f]">{item.unit}</p></td><td className="py-3 text-right">{item.ordered_quantity}</td><td className="py-3 text-right">{item.received_quantity}</td><td className="py-3 text-right font-bold">{item.remaining_quantity}</td>{canViewCosts && <td className="py-3 text-right">{item.unit_cost ? rupiah(item.unit_cost) : "—"}</td>}</tr>)}</tbody>
              </table>
            </div>
            {selected.notes && <p className="mt-4 whitespace-pre-wrap rounded-xl bg-[#f7efe6] p-3 text-sm text-[#80664e]">{selected.notes}</p>}
            {(selected.status === "APPROVED" || selected.status === "PARTIALLY_RECEIVED") && canReceive ? (
              <div className="mt-4 flex flex-col gap-3 rounded-2xl border border-[#d9c6b4] bg-[#fbf5ee] p-4 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-sm text-[#80664e]">Catat penerimaan penuh atau sebagian. Harga dan pemasok akan diambil dari snapshot purchase order, bukan dari input browser.</p>
                <button type="button" onClick={() => openReceive(selected)} className="shrink-0 rounded-xl bg-[#69452d] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#543923]">Catat Penerimaan</button>
              </div>
            ) : null}
            <div className="mt-5 flex flex-wrap justify-end gap-2">
              {canManage && selected.status === "DRAFT" && <button type="button" onClick={() => { setSelected(null); void openEdit(selected); }} className="rounded-xl border border-[#ddc9b5] px-4 py-2.5 text-sm font-semibold text-[#69452d]">Edit Draft</button>}
              {canApprove && selected.status === "DRAFT" && <button type="button" onClick={() => void performAction(selected, "approve")} className="rounded-xl bg-[#69452d] px-4 py-2.5 text-sm font-bold text-white">Setujui</button>}
              {canManage && ["DRAFT", "APPROVED", "PARTIALLY_RECEIVED"].includes(selected.status) && <button type="button" onClick={() => void performAction(selected, "cancel")} className="rounded-xl border border-red-200 px-4 py-2.5 text-sm font-semibold text-red-700">Batalkan</button>}
            </div>
          </section>
        </div>}

        <footer className="border-t border-[#e4d3c2] pt-5 text-center text-xs text-[#a18b77]">LABOR_STATION · Purchase Order Management</footer>
      </div>
    </main>
  );
}
