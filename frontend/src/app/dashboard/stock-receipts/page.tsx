"use client";

import { FormEvent, useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type ApiResult<T = unknown> = {
  message?: string;
  data?: T;
  errors?: Record<string, string[]>;
};

type SupplierOption = { id: number; name: string };
type PurchaseOrderOption = {
  id: number;
  po_number: string;
  supplier: { id: number; name: string } | null;
  status: "APPROVED" | "PARTIALLY_RECEIVED";
  subtotal: string;
};

type IngredientOption = {
  id: number;
  name: string;
  unit: string;
  current_stock: string | number;
};

type ReceiptItemInput = {
  ingredient_id: string;
  purchase_order_item_id?: string;
  quantity: string;
  unit_cost: string;
};

type ReceiptItem = {
  id: number;
  ingredient_id: number;
  ingredient_name: string;
  unit: string;
  quantity: string;
  unit_cost: string;
  line_total: string;
  stock_movement: {
    id: number;
    quantity: string;
    stock_before: string;
    stock_after: string;
  } | null;
};

type Receipt = {
  id: number;
  receipt_number: string;
  supplier_id?: number | null;
  purchase_order_id?: number | null;
  purchase_order_number?: string | null;
  supplier_name: string;
  supplier_invoice_number: string | null;
  received_at: string;
  total_amount: string;
  notes: string | null;
  received_by: { id: number; name: string } | null;
  items_count: number;
  items?: ReceiptItem[];
};

type Pagination = {
  current_page: number;
  last_page: number;
  total: number;
};

const emptyItem = (): ReceiptItemInput => ({
  ingredient_id: "",
  quantity: "",
  unit_cost: "",
});

function formatRupiah(value: number | string): string {
  return new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(Number(value) || 0);
}

function formatQuantity(value: number | string): string {
  return new Intl.NumberFormat("id-ID", {
    maximumFractionDigits: 3,
  }).format(Number(value) || 0);
}

function formatDate(value: string): string {
  return new Date(value).toLocaleString("id-ID", {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

function getErrorMessage(result: ApiResult, fallback: string): string {
  if (result.errors) {
    const firstError = Object.values(result.errors)[0]?.[0];
    if (firstError) return firstError;
  }

  return result.message || fallback;
}

export default function StockReceiptsPage() {
  const [authenticated, setAuthenticated] = useState(false);
  const [authorized, setAuthorized] = useState(false);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const [ingredients, setIngredients] = useState<IngredientOption[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierOption[]>([]);
  const [canViewSuppliers, setCanViewSuppliers] = useState(false);
  const [canViewPurchaseOrders, setCanViewPurchaseOrders] = useState(false);
  const [purchaseOrders, setPurchaseOrders] = useState<PurchaseOrderOption[]>([]);
  const [receipts, setReceipts] = useState<Receipt[]>([]);
  const [pagination, setPagination] = useState<Pagination>({
    current_page: 1,
    last_page: 1,
    total: 0,
  });
  const [page, setPage] = useState(1);

  const [purchaseOrderId, setPurchaseOrderId] = useState("");
  const [supplierId, setSupplierId] = useState("");
  const [supplierName, setSupplierName] = useState("");
  const [supplierInvoice, setSupplierInvoice] = useState("");
  const [receivedAt, setReceivedAt] = useState("");
  const [notes, setNotes] = useState("");
  const [idempotencyKey, setIdempotencyKey] = useState("");
  const [items, setItems] = useState<ReceiptItemInput[]>([emptyItem()]);

  const [selectedReceipt, setSelectedReceipt] = useState<Receipt | null>(null);
  const [detailLoading, setDetailLoading] = useState(false);

  const request = useCallback(
    async (path: string, options: RequestInit = {}): Promise<ApiResult> => {
      const response = await apiRequest(path, options);

      if (response.status === 401) {
        window.location.replace("/");
        throw new Error("Sesi login telah berakhir.");
      }

      const result = (await response.json().catch(() => ({}))) as ApiResult;

      if (!response.ok) {
        throw new Error(getErrorMessage(result, "Permintaan ke server gagal."));
      }

      return result;
    },
    []
  );

  const refreshData = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const [
        ingredientResult,
        receiptResult,
        supplierResult,
        approvedOrderResult,
        partialOrderResult,
      ] = await Promise.all([
        request("/inventory?status=active&per_page=100"),
        request("/inventory/receipts?per_page=15&page=" + page),
        canViewSuppliers ? request("/suppliers/lookup") : Promise.resolve({ data: [] }),
        canViewPurchaseOrders
          ? request("/purchase-orders?status=APPROVED&per_page=100")
          : Promise.resolve({ data: { data: [] } }),
        canViewPurchaseOrders
          ? request("/purchase-orders?status=PARTIALLY_RECEIVED&per_page=100")
          : Promise.resolve({ data: { data: [] } }),
      ]);

      const ingredientPage = ingredientResult.data as { data?: IngredientOption[] } | undefined;
      const receiptPage = receiptResult.data as {
        data?: Receipt[];
        current_page?: number;
        last_page?: number;
        total?: number;
      } | undefined;

      setIngredients(Array.isArray(ingredientPage?.data) ? ingredientPage.data : []);
      const supplierData = supplierResult.data as SupplierOption[] | undefined;
      setSuppliers(Array.isArray(supplierData) ? supplierData : []);
      const approvedOrders = (approvedOrderResult.data as { data?: PurchaseOrderOption[] } | undefined)?.data || [];
      const partialOrders = (partialOrderResult.data as { data?: PurchaseOrderOption[] } | undefined)?.data || [];
      setPurchaseOrders([...approvedOrders, ...partialOrders]);
      setReceipts(Array.isArray(receiptPage?.data) ? receiptPage.data : []);
      setPagination({
        current_page: Number(receiptPage?.current_page || 1),
        last_page: Number(receiptPage?.last_page || 1),
        total: Number(receiptPage?.total || 0),
      });
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal memuat penerimaan stok.");
    } finally {
      setLoading(false);
    }
  }, [canViewPurchaseOrders, canViewSuppliers, page, request]);

  useEffect(() => {
    let active = true;

    async function verifySession() {
      try {
        const response = await apiRequest("/me");

        if (!response.ok) {
          window.location.replace("/");
          return;
        }

        const result = (await response.json()) as {
          user?: { id?: number; role?: string; permissions?: string[] };
        };
        const user = result.user;
        const owner = user?.role === "owner";
        const permissions = user?.permissions || [];
        const canView = owner || permissions.includes("inventory.view");
        const canReceive = owner || permissions.includes("inventory.stock.manage");
        const canViewSupplierDirectory = owner || permissions.includes("supplier.view") || permissions.includes("supplier.manage");
        const canViewPurchaseOrderList = owner || permissions.includes("purchase_order.view") || permissions.includes("purchase_order.manage") || permissions.includes("purchase_order.approve");

        if (!active) return;

        if (!user?.id || !canView || !canReceive) {
          setAuthorized(false);
          setAuthenticated(true);
          setLoading(false);
          return;
        }

        setCanViewSuppliers(canViewSupplierDirectory);
        setCanViewPurchaseOrders(canViewPurchaseOrderList);
        setAuthorized(true);
        setAuthenticated(true);
      } catch {
        if (active) window.location.replace("/");
      }
    }

    void verifySession();

    return () => {
      active = false;
    };
  }, []);

  useEffect(() => {
    if (!authenticated || !authorized) return;

    queueMicrotask(() => {
      void refreshData();
    });
  }, [authenticated, authorized, refreshData]);

  const previewTotal = useMemo(
    () =>
      items.reduce(
        (total, item) =>
          total + (Number(item.quantity) || 0) * (Number(item.unit_cost) || 0),
        0
      ),
    [items]
  );

  function updateItem(index: number, field: keyof ReceiptItemInput, value: string) {
    setIdempotencyKey("");
    setItems((current) =>
      current.map((item, itemIndex) =>
        itemIndex === index ? { ...item, [field]: value } : item
      )
    );
  }

  function addItem() {
    setIdempotencyKey("");
    setItems((current) => [...current, emptyItem()]);
  }

  function removeItem(index: number) {
    setIdempotencyKey("");
    setItems((current) =>
      current.length === 1
        ? [emptyItem()]
        : current.filter((_, itemIndex) => itemIndex !== index)
    );
  }

  async function selectPurchaseOrder(value: string) {
    setIdempotencyKey("");
    setPurchaseOrderId(value);
    setSupplierId("");
    setSupplierName("");
    setSupplierInvoice("");

    if (!value) {
      setItems([emptyItem()]);
      return;
    }

    try {
      const result = await request(`/purchase-orders/${value}`);
      const order = result.data as {
        items?: Array<{
          id: number;
          ingredient_id: number;
          ordered_quantity: string;
          received_quantity: string;
          remaining_quantity: string;
          unit_cost: string;
        }>;
      };

      const remainingItems = (order.items || []).filter(
        (item) => Number(item.remaining_quantity) > 0
      );

      if (remainingItems.length === 0) {
        throw new Error("Purchase order ini tidak memiliki sisa kuantitas untuk diterima.");
      }

      setItems(remainingItems.map((item) => ({
        ingredient_id: String(item.ingredient_id),
        purchase_order_item_id: String(item.id),
        quantity: item.remaining_quantity,
        unit_cost: item.unit_cost,
      })));
    } catch (cause) {
      setPurchaseOrderId("");
      setItems([emptyItem()]);
      setError(cause instanceof Error ? cause.message : "Gagal memuat detail purchase order.");
    }
  }

  async function submitReceipt(event: FormEvent<HTMLFormElement>) {
    event.preventDefault();
    setSaving(true);
    setError("");
    setSuccess("");

    const requestKey = idempotencyKey || window.crypto.randomUUID();
    setIdempotencyKey(requestKey);

    try {
      await request("/inventory/receipts", {
        method: "POST",
        body: JSON.stringify({
          idempotency_key: requestKey,
          ...(purchaseOrderId
            ? { purchase_order_id: Number(purchaseOrderId) }
            : supplierId
              ? { supplier_id: Number(supplierId) }
              : { supplier_name: supplierName.trim() }),
          supplier_invoice_number: supplierInvoice.trim() || null,
          received_at: receivedAt,
          notes: notes.trim() || null,
          items: items.map((item) => purchaseOrderId
            ? {
                purchase_order_item_id: Number(item.purchase_order_item_id),
                quantity: item.quantity,
              }
            : {
                ingredient_id: Number(item.ingredient_id),
                quantity: item.quantity,
                unit_cost: item.unit_cost,
              }),
        }),
      });

      setSuccess("Penerimaan stok berhasil disimpan. Saldo inventaris sudah diperbarui.");
      setIdempotencyKey("");
      setPurchaseOrderId("");
      setSupplierId("");
      setSupplierName("");
      setSupplierInvoice("");
      setNotes("");
      setItems([emptyItem()]);
      setPage(1);
      await refreshData();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan penerimaan stok.");
    } finally {
      setSaving(false);
    }
  }

  async function openDetail(receipt: Receipt) {
    setDetailLoading(true);
    setError("");

    try {
      const result = await request("/inventory/receipts/" + receipt.id);
      setSelectedReceipt(result.data as Receipt);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal mengambil detail penerimaan.");
    } finally {
      setDetailLoading(false);
    }
  }

  if (loading && !authenticated) {
    return (
      <main className="min-h-screen bg-[#f7f0e8] p-6 text-[#543923]">
        <div className="mx-auto max-w-5xl rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8">
          Memverifikasi sesi dan hak akses...
        </div>
      </main>
    );
  }

  if (!authorized) {
    return (
      <main className="min-h-screen bg-[#f7f0e8] p-6 text-[#543923]">
        <div className="mx-auto max-w-2xl rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8">
          <h1 className="text-xl font-black">Akses tidak tersedia</h1>
          <p className="mt-2 text-sm text-[#92775f]">
            Halaman penerimaan stok membutuhkan izin inventory.view dan inventory.stock.manage.
          </p>
          <Link href="/dashboard/inventory" className="mt-5 inline-flex rounded-xl bg-[#543923] px-4 py-2.5 text-sm font-bold text-white">
            Kembali ke inventaris
          </Link>
        </div>
      </main>
    );
  }

  return (
    <main className="min-h-screen bg-[#f7f0e8] text-[#392619]">
      <div className="mx-auto max-w-[1450px] space-y-7 p-4 sm:p-7 lg:p-9">
        <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              Inventory / Purchasing
            </p>
            <h1 className="mt-2 text-2xl font-black sm:text-3xl">
              Penerimaan Stok
            </h1>
            <p className="mt-2 max-w-2xl text-sm text-[#92775f]">
              Catat barang dari pemasok, biaya pembelian, dan penambahan saldo bahan baku dalam satu proses yang terlacak.
            </p>
          </div>

          <div className="flex flex-wrap gap-2">
            {canViewPurchaseOrders && <Link href="/dashboard/purchase-orders" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">Purchase Order</Link>}
            {canViewSuppliers && <Link href="/dashboard/suppliers" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">
              Pemasok
            </Link>}
            <Link href="/dashboard/inventory" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">
              ← Inventaris
            </Link>
            <Link href="/dashboard" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">
              Dashboard
            </Link>
          </div>
        </header>

        {error && (
          <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-medium text-red-700">
            {error}
          </div>
        )}
        {success && (
          <div role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm font-medium text-emerald-800">
            {success}
          </div>
        )}

        <section className="grid gap-6 xl:grid-cols-[minmax(0,1.2fr)_minmax(360px,0.8fr)]">
          <form onSubmit={submitReceipt} className="space-y-5 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
            <div>
              <p className="text-xs font-bold uppercase tracking-[0.18em] text-[#9b795b]">
                New receiving record
              </p>
              <h2 className="mt-1 text-xl font-black">Penerimaan baru</h2>
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
              {canViewPurchaseOrders && (
                <label className="space-y-2 sm:col-span-2">
                  <span className="text-sm font-bold text-[#69452d]">Purchase order (opsional)</span>
                  <select
                    value={purchaseOrderId}
                    onChange={(event) => void selectPurchaseOrder(event.target.value)}
                    disabled={saving}
                    className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none focus:border-[#8b6140]"
                  >
                    <option value="">Penerimaan manual / tanpa PO</option>
                    {purchaseOrders.map((order) => (
                      <option key={order.id} value={order.id}>
                        {order.po_number} · {order.supplier?.name || "Pemasok"} · {order.status === "APPROVED" ? "Disetujui" : "Diterima sebagian"}
                      </option>
                    ))}
                  </select>
                  <span className="block text-xs text-[#92775f]">
                    Jika PO dipilih, pemasok, bahan, dan harga otomatis diambil dari dokumen yang telah disetujui.
                    {" "}<Link href="/dashboard/purchase-orders" className="font-bold underline">Kelola purchase order</Link>
                  </span>
                </label>
              )}
              {purchaseOrderId && (
                <div className="sm:col-span-2 rounded-xl border border-[#d8e7dc] bg-[#f0f8f2] p-3 text-sm text-[#315b3e]">
                  Mode penerimaan berdasarkan PO aktif. Sistem hanya mengizinkan sisa kuantitas dan memakai harga snapshot PO.
                </div>
              )}
              {!purchaseOrderId && canViewSuppliers && (
                <label className="space-y-2 sm:col-span-2">
                  <span className="text-sm font-bold text-[#69452d]">Pemasok terdaftar (opsional)</span>
                  <select
                    value={supplierId}
                    onChange={(event) => {
                      setIdempotencyKey("");
                      setSupplierId(event.target.value);
                      if (event.target.value) setSupplierName("");
                    }}
                    className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none focus:border-[#8b6140]"
                  >
                    <option value="">Pilih pemasok atau isi nama manual</option>
                    {suppliers.map((supplier) => (
                      <option key={supplier.id} value={supplier.id}>{supplier.name}</option>
                    ))}
                  </select>
                  <span className="block text-xs text-[#92775f]">
                    Pemasok nonaktif tidak tersedia. Nama dan identitas pemasok terdaftar ditentukan server.
                    {" "}<Link href="/dashboard/suppliers" className="font-bold underline">Kelola pemasok</Link>
                  </span>
                </label>
              )}
              {!purchaseOrderId && !supplierId && (
                <label className="space-y-2 sm:col-span-2">
                  <span className="text-sm font-bold text-[#69452d]">Nama pemasok manual *</span>
                  <input
                    required
                    maxLength={150}
                    value={supplierName}
                    onChange={(event) => {
                      setIdempotencyKey("");
                      setSupplierName(event.target.value);
                    }}
                    placeholder="Contoh: Supplier Kopi Nusantara"
                    className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none transition focus:border-[#8b6140] focus:ring-2 focus:ring-[#ead8c6]"
                  />
                </label>
              )}

              <label className="space-y-2">
                <span className="text-sm font-bold text-[#69452d]">Nomor faktur pemasok</span>
                <input
                  maxLength={100}
                  value={supplierInvoice}
                  onChange={(event) => {
                    setIdempotencyKey("");
                    setSupplierInvoice(event.target.value);
                  }}
                  placeholder="Opsional, harus unik per pemasok"
                  className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none transition focus:border-[#8b6140] focus:ring-2 focus:ring-[#ead8c6]"
                />
              </label>

              <label className="space-y-2">
                <span className="text-sm font-bold text-[#69452d]">Tanggal diterima *</span>
                <input
                  type="datetime-local"
                  required
                  value={receivedAt}
                  onChange={(event) => {
                    setIdempotencyKey("");
                    setReceivedAt(event.target.value);
                  }}
                  className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none focus:border-[#8b6140] focus:ring-2 focus:ring-[#ead8c6]"
                />
              </label>
            </div>

            <div className="space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h3 className="font-extrabold">Rincian bahan baku</h3>
                  <p className="mt-1 text-xs text-[#92775f]">
                    Satu bahan hanya boleh muncul sekali dalam satu faktur penerimaan.
                  </p>
                </div>
                {!purchaseOrderId && <button
                  type="button"
                  onClick={addItem}
                  className="rounded-xl border border-[#cdb59f] px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f5eadf]"
                >
                  + Tambah baris
                </button>}
              </div>

              {items.map((item, index) => (
                <div key={index} className="grid gap-3 rounded-xl border border-[#eadccf] bg-[#fffdf9] p-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,1.4fr)_minmax(100px,0.7fr)_minmax(120px,0.8fr)_auto]">
                  <label className="space-y-2 sm:col-span-2 lg:col-span-1">
                    <span className="text-xs font-bold text-[#8b735e]">Bahan baku *</span>
                    <select
                      required={!purchaseOrderId}
                      disabled={Boolean(purchaseOrderId)}
                      value={item.ingredient_id}
                      onChange={(event) => updateItem(index, "ingredient_id", event.target.value)}
                      className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                    >
                      <option value="">Pilih bahan</option>
                      {ingredients.map((ingredient) => (
                        <option
                          key={ingredient.id}
                          value={ingredient.id}
                          disabled={items.some((other, otherIndex) => otherIndex !== index && other.ingredient_id === String(ingredient.id))}
                        >
                          {ingredient.name} — stok {formatQuantity(ingredient.current_stock)} {ingredient.unit}
                        </option>
                      ))}
                    </select>
                  </label>

                  <label className="space-y-2">
                    <span className="text-xs font-bold text-[#8b735e]">Kuantitas *</span>
                    <input
                      required
                      inputMode="decimal"
                      pattern="[0-9]+([.][0-9]{1,3})?"
                      value={item.quantity}
                      onChange={(event) => updateItem(index, "quantity", event.target.value)}
                      placeholder="0.000"
                      className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                    />
                  </label>

                  <label className="space-y-2">
                    <span className="text-xs font-bold text-[#8b735e]">Harga / satuan (Rp) *</span>
                    <input
                      required
                      readOnly={Boolean(purchaseOrderId)}
                      inputMode="decimal"
                      pattern="[0-9]+([.][0-9]{1,2})?"
                      value={item.unit_cost}
                      onChange={(event) => updateItem(index, "unit_cost", event.target.value)}
                      placeholder="12000.00"
                      className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                    />
                  </label>

                  <div className="flex items-end justify-between gap-2 lg:flex-col lg:items-end lg:justify-center">
                    <span className="text-xs font-bold text-[#8b735e]">
                      {formatRupiah((Number(item.quantity) || 0) * (Number(item.unit_cost) || 0))}
                    </span>
                    <button
                      type="button"
                      onClick={() => removeItem(index)}
                      disabled={items.length === 1}
                      aria-label={"Hapus baris " + (index + 1)}
                      className="rounded-lg px-2 py-1 text-xs font-bold text-red-700 hover:bg-red-50"
                    >
                      Hapus
                    </button>
                  </div>
                </div>
              ))}
            </div>

            <label className="block space-y-2">
              <span className="text-sm font-bold text-[#69452d]">Catatan</span>
              <textarea
                rows={3}
                maxLength={2000}
                value={notes}
                onChange={(event) => {
                  setIdempotencyKey("");
                  setNotes(event.target.value);
                }}
                placeholder="Catatan kondisi barang, nomor surat jalan, dan informasi tambahan..."
                className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none focus:border-[#8b6140] focus:ring-2 focus:ring-[#ead8c6]"
              />
            </label>

            <div className="flex flex-col justify-between gap-4 rounded-xl bg-[#f4e9dc] p-4 sm:flex-row sm:items-center">
              <div>
                <p className="text-xs font-bold uppercase tracking-[0.15em] text-[#8b735e]">
                  Estimasi nilai penerimaan
                </p>
                <p className="mt-1 text-2xl font-black text-[#543923]">
                  {formatRupiah(previewTotal)}
                </p>
                <p className="mt-1 text-xs text-[#92775f]">
                  Total final dihitung ulang oleh server.
                </p>
              </div>
              <button
                type="submit"
                disabled={saving || ingredients.length === 0}
                className="rounded-xl bg-[#543923] px-6 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#69452d] disabled:cursor-not-allowed disabled:opacity-50"
              >
                {saving ? "Menyimpan..." : "Simpan penerimaan stok"}
              </button>
            </div>
          </form>

          <section className="space-y-4 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-6">
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-xs font-bold uppercase tracking-[0.18em] text-[#9b795b]">
                  Receiving history
                </p>
                <h2 className="mt-1 text-xl font-black">Riwayat penerimaan</h2>
                <p className="mt-1 text-xs text-[#92775f]">
                  {pagination.total} dokumen penerimaan tercatat.
                </p>
              </div>
              <button
                type="button"
                onClick={() => void refreshData()}
                disabled={loading}
                className="rounded-lg border border-[#d9c6b4] px-3 py-2 text-xs font-bold text-[#69452d] hover:bg-[#f5eadf] disabled:opacity-50"
              >
                Refresh
              </button>
            </div>

            {loading ? (
              <p className="rounded-xl bg-[#f7f0e8] p-4 text-sm text-[#92775f]">Memuat riwayat...</p>
            ) : receipts.length === 0 ? (
              <div className="rounded-xl border border-dashed border-[#d9c6b4] p-6 text-center">
                <p className="font-bold text-[#69452d]">Belum ada penerimaan stok</p>
                <p className="mt-1 text-xs text-[#92775f]">Dokumen yang disimpan akan muncul di sini.</p>
              </div>
            ) : (
              <div className="space-y-3">
                {receipts.map((receipt) => (
                  <article key={receipt.id} className="rounded-xl border border-[#eadccf] bg-white p-4">
                    <div className="flex items-start justify-between gap-3">
                      <div className="min-w-0">
                        <p className="truncate text-sm font-extrabold text-[#543923]">
                          {receipt.supplier_name}
                        </p>
                        <p className="mt-1 text-xs text-[#92775f]">{receipt.receipt_number}</p>
                        {receipt.purchase_order_number && <p className="mt-1 text-[11px] font-bold text-violet-700">PO: {receipt.purchase_order_number}</p>}
                      </div>
                      <p className="shrink-0 text-sm font-black text-[#69452d]">
                        {formatRupiah(receipt.total_amount)}
                      </p>
                    </div>
                    <div className="mt-3 flex flex-wrap justify-between gap-2 text-xs text-[#92775f]">
                      <span>{formatDate(receipt.received_at)}</span>
                      <span>{receipt.items_count} bahan</span>
                    </div>
                    {receipt.supplier_invoice_number && (
                      <p className="mt-2 text-xs text-[#92775f]">Faktur: {receipt.supplier_invoice_number}</p>
                    )}
                    <button
                      type="button"
                      onClick={() => void openDetail(receipt)}
                      disabled={detailLoading}
                      className="mt-3 text-xs font-extrabold text-[#805331] underline decoration-[#c6a98e] underline-offset-4 hover:text-[#543923] disabled:opacity-50"
                    >
                      Lihat rincian
                    </button>
                  </article>
                ))}
              </div>
            )}

            {pagination.last_page > 1 && (
              <div className="flex items-center justify-between border-t border-[#eadccf] pt-4">
                <button
                  type="button"
                  disabled={page <= 1 || loading}
                  onClick={() => setPage((current) => Math.max(1, current - 1))}
                  className="rounded-lg border border-[#d9c6b4] px-3 py-2 text-xs font-bold disabled:opacity-40"
                >
                  Sebelumnya
                </button>
                <span className="text-xs font-semibold text-[#92775f]">
                  {pagination.current_page} / {pagination.last_page}
                </span>
                <button
                  type="button"
                  disabled={page >= pagination.last_page || loading}
                  onClick={() => setPage((current) => current + 1)}
                  className="rounded-lg border border-[#d9c6b4] px-3 py-2 text-xs font-bold disabled:opacity-40"
                >
                  Berikutnya
                </button>
              </div>
            )}
          </section>
        </section>
      </div>

      {selectedReceipt && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="presentation" onMouseDown={(event) => {
          if (event.target === event.currentTarget) setSelectedReceipt(null);
        }}>
          <section role="dialog" aria-modal="true" aria-labelledby="receipt-detail-title" className="max-h-[90vh] w-full max-w-3xl overflow-y-auto rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-2xl sm:p-7">
            <div className="flex items-start justify-between gap-4">
              <div>
                <p className="text-xs font-bold uppercase tracking-[0.16em] text-[#9b795b]">Receipt detail</p>
                <h2 id="receipt-detail-title" className="mt-1 text-xl font-black">Rincian penerimaan stok</h2>
                <p className="mt-1 text-xs text-[#92775f]">{selectedReceipt.receipt_number}</p>
              </div>
              <button type="button" onClick={() => setSelectedReceipt(null)} aria-label="Tutup rincian" className="rounded-lg px-3 py-2 text-sm font-bold text-[#69452d] hover:bg-[#f1e4d7]">
                Tutup
              </button>
            </div>

            <div className="mt-5 grid gap-3 rounded-xl bg-[#f4e9dc] p-4 sm:grid-cols-2">
              <div>
                <p className="text-xs text-[#92775f]">Pemasok</p>
                <p className="mt-1 font-bold">{selectedReceipt.supplier_name}</p>
              </div>
              {selectedReceipt.purchase_order_number && (
                <div>
                  <p className="text-xs text-[#92775f]">Purchase Order</p>
                  <p className="mt-1 font-bold">{selectedReceipt.purchase_order_number}</p>
                </div>
              )}
              <div>
                <p className="text-xs text-[#92775f]">Nomor faktur</p>
                <p className="mt-1 font-bold">{selectedReceipt.supplier_invoice_number || "—"}</p>
              </div>
              <div>
                <p className="text-xs text-[#92775f]">Tanggal diterima</p>
                <p className="mt-1 font-bold">{formatDate(selectedReceipt.received_at)}</p>
              </div>
              <div>
                <p className="text-xs text-[#92775f]">Dicatat oleh</p>
                <p className="mt-1 font-bold">{selectedReceipt.received_by?.name || "—"}</p>
              </div>
            </div>

            <div className="mt-5 overflow-x-auto rounded-xl border border-[#eadccf]">
              <table className="w-full min-w-[620px] text-left text-sm">
                <thead className="bg-[#f4e9dc] text-xs uppercase tracking-wide text-[#805f42]">
                  <tr>
                    <th className="px-4 py-3">Bahan</th>
                    <th className="px-4 py-3 text-right">Jumlah</th>
                    <th className="px-4 py-3 text-right">Harga / unit</th>
                    <th className="px-4 py-3 text-right">Subtotal</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[#eadccf]">
                  {(selectedReceipt.items || []).map((item) => (
                    <tr key={item.id}>
                      <td className="px-4 py-3">
                        <p className="font-bold">{item.ingredient_name}</p>
                        <p className="mt-1 text-xs text-[#92775f]">{item.unit}</p>
                      </td>
                      <td className="px-4 py-3 text-right tabular-nums">
                        {formatQuantity(item.quantity)} {item.unit}
                      </td>
                      <td className="px-4 py-3 text-right tabular-nums">{formatRupiah(item.unit_cost)}</td>
                      <td className="px-4 py-3 text-right font-bold tabular-nums">{formatRupiah(item.line_total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <div className="mt-4 flex flex-col justify-between gap-2 sm:flex-row sm:items-center">
              <p className="text-sm text-[#92775f]">{selectedReceipt.notes || "Tidak ada catatan."}</p>
              <p className="text-xl font-black text-[#543923]">{formatRupiah(selectedReceipt.total_amount)}</p>
            </div>
          </section>
        </div>
      )}
    </main>
  );
}
