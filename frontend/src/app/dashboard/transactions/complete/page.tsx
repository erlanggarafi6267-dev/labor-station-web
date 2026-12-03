"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";
import { apiRequest } from "@/lib/api";

type ApiError = {
  message?: string;
  errors?: Record<string, string[]>;
};

type ApiResult<T> = ApiError & {
  data?: T;
  user?: {
    id: number;
    name: string;
    role: string;
  };
};

type Paginated<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
};

type TransactionItem = {
  id: number;
  item_type: "CATALOG" | "MANUAL";
  product_id: number | null;
  product_name_snapshot: string;
  temperature: string | null;
  quantity: number;
  unit_price: number;
  subtotal: number;
};

type Transaction = {
  id: number;
  invoice_number: string;
  customer_name: string | null;
  sales_channel: "OFFLINE" | "GRABFOOD";
  order_status: string;
  payment_status: string;
  total: number;
  items: TransactionItem[];
};

type Ingredient = {
  id: number;
  name: string;
  unit: string;
  current_stock: string | number;
  is_active: boolean;
};

type Suggestion = {
  transaction_item_id: number;
  product_name: string;
  temperature: string | null;
  item_quantity: number;
  ingredient_id: number;
  ingredient_name: string;
  unit: string;
  current_stock: string | number;
  quantity_per_unit: string;
  quantity: string;
};

type SuggestionsResponse = {
  transaction_id: number;
  invoice_number: string;
  suggestions: Suggestion[];
  has_recipe: boolean;
  suggestion_count: number;
  items_without_recipe_snapshot: Array<{
    transaction_item_id: number;
    product_name: string;
  }>;
};

type UsageLine = {
  id: string;
  transaction_item_id: number;
  ingredient_id: number;
  product_name: string;
  ingredient_name: string;
  unit: string;
  current_stock: string | number;
  quantity: string;
  source: "RECIPE" | "MANUAL";
};

type CompletionResponse = {
  transaction_id: number;
  invoice_number: string;
  order_status: "COMPLETED";
  payment_status: "PAID";
  completed_at: string;
  consumption_id: number;
  usage_count: number;
  already_completed?: boolean;
};

const QUANTITY_PATTERN = /^\d{1,11}(?:\.\d{1,3})?$/;

function getError(result: ApiError, fallback: string): string {
  if (result.errors) {
    const first = Object.values(result.errors)[0]?.[0];
    if (first) return first;
  }

  return result.message || fallback;
}

function money(value: number): string {
  return new Intl.NumberFormat("id-ID", {
    style: "currency",
    currency: "IDR",
    maximumFractionDigits: 0,
  }).format(value);
}

function quantity(value: number | string): string {
  return new Intl.NumberFormat("id-ID", {
    maximumFractionDigits: 3,
  }).format(Number(value) || 0);
}

function newRowId(): string {
  return window.crypto?.randomUUID?.()
    ?? `manual-${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

export default function CompleteOrdersPage() {
  const [authChecking, setAuthChecking] = useState(true);
  const [authorized, setAuthorized] = useState(false);
  const [loading, setLoading] = useState(false);
  const [loadingSuggestions, setLoadingSuggestions] = useState(false);
  const [suggestionsReady, setSuggestionsReady] = useState(false);
  const [refreshToken, setRefreshToken] = useState(0);
  const [submitting, setSubmitting] = useState(false);

  const [transactions, setTransactions] = useState<Transaction[]>([]);
  const [ingredients, setIngredients] = useState<Ingredient[]>([]);
  const [selectedTransactionId, setSelectedTransactionId] = useState("");
  const [usageLines, setUsageLines] = useState<UsageLine[]>([]);
  const [itemsWithoutSnapshot, setItemsWithoutSnapshot] = useState<
    SuggestionsResponse["items_without_recipe_snapshot"]
  >([]);

  const [manualItemId, setManualItemId] = useState("");
  const [manualIngredientId, setManualIngredientId] = useState("");
  const [manualQuantity, setManualQuantity] = useState("");

  const [error, setError] = useState("");
  const [success, setSuccess] = useState("");

  const request = useCallback(
    async <T = unknown,>(
      path: string,
      options: RequestInit = {}
    ): Promise<ApiResult<T>> => {
      const response = await apiRequest(path, options);

      if (response.status === 401) {
        window.location.replace("/");
        throw new Error("Sesi login telah berakhir.");
      }

      const result = (await response.json().catch(() => ({}))) as ApiResult<T>;

      if (!response.ok) {
        throw new Error(getError(result, "Permintaan ke server gagal."));
      }

      return result;
    },
    []
  );

  const selectedTransaction = useMemo(
    () => transactions.find((transaction) => String(transaction.id) === selectedTransactionId) || null,
    [transactions, selectedTransactionId]
  );

  const activeIngredients = useMemo(
    () => ingredients.filter((ingredient) => ingredient.is_active),
    [ingredients]
  );

  const catalogItems = useMemo(
    () => (selectedTransaction?.items || []).filter(
      (item) => item.item_type === "CATALOG" && item.product_id !== null
    ),
    [selectedTransaction]
  );

  const loadTransactions = useCallback(async () => {
    const first = await request<Paginated<Transaction>>(
      "/transactions?order_status=READY&payment_status=PAID&per_page=100&page=1"
    );
    const firstPage = first.data;

    if (!firstPage) {
      throw new Error("Respons daftar transaksi tidak lengkap.");
    }

    const pages = await Promise.all(
      Array.from({ length: Math.max(0, firstPage.last_page - 1) }, (_, index) =>
        request<Paginated<Transaction>>(
          `/transactions?order_status=READY&payment_status=PAID&per_page=100&page=${index + 2}`
        )
      )
    );

    return [
      ...firstPage.data,
      ...pages.flatMap((page) => page.data?.data || []),
    ];
  }, [request]);

  const loadIngredients = useCallback(async () => {
    const first = await request<Paginated<Ingredient>>(
      "/inventory?per_page=100&page=1"
    );
    const firstPage = first.data;

    if (!firstPage) {
      throw new Error("Respons daftar bahan baku tidak lengkap.");
    }

    const pages = await Promise.all(
      Array.from({ length: Math.max(0, firstPage.last_page - 1) }, (_, index) =>
        request<Paginated<Ingredient>>(
          `/inventory?per_page=100&page=${index + 2}`
        )
      )
    );

    return [
      ...firstPage.data,
      ...pages.flatMap((page) => page.data?.data || []),
    ];
  }, [request]);

  const loadInitialData = useCallback(async () => {
    setLoading(true);
    setError("");

    try {
      const me = await request<never>("/me");
      if (me.user?.role !== "owner") {
        setAuthorized(false);
        return;
      }

      setAuthorized(true);

      const [transactionRows, ingredientRows] = await Promise.all([
        loadTransactions(),
        loadIngredients(),
      ]);

      setTransactions(transactionRows);
      setIngredients(ingredientRows);

      if (transactionRows.length > 0) {
        setSelectedTransactionId(String(transactionRows[0].id));
      } else {
        setSelectedTransactionId("");
      }
      setRefreshToken((current) => current + 1);
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal memuat antrean transaksi.");
    } finally {
      setLoading(false);
      setAuthChecking(false);
    }
  }, [loadIngredients, loadTransactions, request]);

  const loadSuggestions = useCallback(
    async (transactionId: string) => {
      if (!transactionId) {
        setUsageLines([]);
        setItemsWithoutSnapshot([]);
        setSuggestionsReady(false);
        setManualItemId("");
        setManualIngredientId("");
        setManualQuantity("");
        setError("");
        setSuccess("");
        return;
      }

      setSuggestionsReady(false);
      setManualItemId("");
      setManualIngredientId("");
      setManualQuantity("");
      setLoadingSuggestions(true);
      setError("");

      try {
        const result = await request<SuggestionsResponse>(
          `/transactions/${transactionId}/inventory-suggestions`
        );
        const data = result.data;

        if (!data) {
          throw new Error("Respons saran pemakaian stok tidak lengkap.");
        }

        setUsageLines(
          data.suggestions.map((suggestion) => ({
            id: `recipe-${suggestion.transaction_item_id}-${suggestion.ingredient_id}`,
            transaction_item_id: suggestion.transaction_item_id,
            ingredient_id: suggestion.ingredient_id,
            product_name: suggestion.product_name,
            ingredient_name: suggestion.ingredient_name,
            unit: suggestion.unit,
            current_stock: suggestion.current_stock,
            quantity: suggestion.quantity,
            source: "RECIPE",
          }))
        );
        setItemsWithoutSnapshot(data.items_without_recipe_snapshot || []);
        setSuggestionsReady(true);
      } catch (err) {
        setUsageLines([]);
        setItemsWithoutSnapshot([]);
        setSuggestionsReady(false);
        setError(err instanceof Error ? err.message : "Gagal memuat saran pemakaian.");
      } finally {
        setLoadingSuggestions(false);
      }
    },
    [request]
  );

  useEffect(() => {
    void Promise.resolve().then(loadInitialData);
  }, [loadInitialData]);

  useEffect(() => {
    if (!authChecking && authorized) {
      void Promise.resolve().then(() => loadSuggestions(selectedTransactionId));
    }
  }, [authChecking, authorized, loadSuggestions, refreshToken, selectedTransactionId]);

  const updateQuantity = (id: string, value: string) => {
    setUsageLines((current) => current.map((line) =>
      line.id === id ? { ...line, quantity: value } : line
    ));
  };

  const removeUsageLine = (id: string) => {
    setUsageLines((current) => current.filter((line) => line.id !== id));
  };

  const addManualUsage = () => {
    if (!selectedTransaction) return;

    const item = catalogItems.find((row) => String(row.id) === manualItemId);
    const ingredient = activeIngredients.find((row) => String(row.id) === manualIngredientId);

    if (!item || !ingredient) {
      setError("Pilih item katalog dan bahan baku yang valid.");
      return;
    }

    if (!QUANTITY_PATTERN.test(manualQuantity) || Number(manualQuantity) <= 0) {
      setError("Jumlah pemakaian harus lebih besar dari nol dan maksimal tiga angka desimal.");
      return;
    }

    const duplicate = usageLines.some(
      (line) => line.transaction_item_id === item.id && line.ingredient_id === ingredient.id
    );

    if (duplicate) {
      setError("Bahan yang sama sudah dicatat untuk item transaksi tersebut. Ubah baris yang ada.");
      return;
    }

    setUsageLines((current) => [
      ...current,
      {
        id: newRowId(),
        transaction_item_id: item.id,
        ingredient_id: ingredient.id,
        product_name: item.product_name_snapshot,
        ingredient_name: ingredient.name,
        unit: ingredient.unit,
        current_stock: ingredient.current_stock,
        quantity: manualQuantity,
        source: "MANUAL",
      },
    ]);

    setManualItemId("");
    setManualIngredientId("");
    setManualQuantity("");
    setError("");
  };

  const completeTransaction = async () => {
    if (!selectedTransaction) return;

    const invalidLine = usageLines.find(
      (line) => !QUANTITY_PATTERN.test(line.quantity) || Number(line.quantity) <= 0
    );

    if (invalidLine) {
      setError(`Jumlah pemakaian untuk ${invalidLine.ingredient_name} tidak valid.`);
      return;
    }

    const zeroUsage = usageLines.length === 0;
    const confirmation = zeroUsage
      ? "Tidak ada pemakaian bahan baku yang akan dicatat. Konfirmasi nol pemakaian dan selesaikan transaksi?"
      : `Selesaikan ${selectedTransaction.invoice_number} dan kurangi stok berdasarkan ${usageLines.length} baris pemakaian?`;

    if (!window.confirm(confirmation)) return;

    setSubmitting(true);
    setError("");
    setSuccess("");

    try {
      const result = await request<CompletionResponse>(
        `/transactions/${selectedTransaction.id}/complete`,
        {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            usages: usageLines.map((line) => ({
              transaction_item_id: line.transaction_item_id,
              ingredient_id: line.ingredient_id,
              quantity: line.quantity,
            })),
          }),
        }
      );

      const data = result.data;
      if (!data) {
        throw new Error("Respons penyelesaian transaksi tidak lengkap.");
      }

      setSuccess(
        data.already_completed
          ? `${data.invoice_number} sudah pernah diselesaikan. Tidak ada pengurangan stok tambahan.`
          : `${data.invoice_number} berhasil diselesaikan. ${data.usage_count} baris pemakaian stok tercatat.`
      );

      setUsageLines([]);
      setItemsWithoutSnapshot([]);
      setSuggestionsReady(false);
      setSelectedTransactionId("");

      const [refreshed, refreshedIngredients] = await Promise.all([
        loadTransactions(),
        loadIngredients(),
      ]);
      setTransactions(refreshed);
      setIngredients(refreshedIngredients);
      if (refreshed.length > 0) {
        setSelectedTransactionId(String(refreshed[0].id));
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyelesaikan transaksi.");
    } finally {
      setSubmitting(false);
    }
  };

  if (authChecking) {
    return (
      <main className="mx-auto max-w-7xl p-6">
        <div className="rounded-2xl border border-slate-200 bg-white p-8 text-sm text-slate-600 shadow-sm">
          Memeriksa akses Owner...
        </div>
      </main>
    );
  }

  if (!authorized) {
    return (
      <main className="mx-auto max-w-3xl p-6">
        <div role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 p-6 text-rose-800">
          {error || "Halaman ini hanya dapat digunakan oleh Owner."}
        </div>
      </main>
    );
  }

  return (
    <main className="mx-auto max-w-7xl space-y-6 p-4 sm:p-6">
      <header className="flex flex-col gap-4 rounded-3xl border border-slate-200 bg-white p-6 shadow-sm md:flex-row md:items-end md:justify-between">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.2em] text-emerald-700">
            Inventory control / order completion
          </p>
          <h1 className="mt-2 text-2xl font-bold tracking-tight text-slate-950 sm:text-3xl">
            Penyelesaian Pesanan & Pemakaian Stok
          </h1>
          <p className="mt-2 max-w-2xl text-sm leading-6 text-slate-600">
            Tinjau pemakaian aktual bahan baku sebelum pesanan ditandai selesai. Pengurangan stok,
            pencatatan ledger, dan perubahan status transaksi dilakukan dalam satu transaksi database.
          </p>
        </div>
        <div className="flex flex-wrap gap-2">
          <Link
            href="/dashboard/recipes"
            className="rounded-xl border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700 transition hover:bg-slate-50"
          >
            Kelola resep
          </Link>
          <Link
            href="/dashboard/transactions"
            className="rounded-xl bg-slate-950 px-4 py-2 text-sm font-semibold text-white transition hover:bg-slate-800"
          >
            POS transaksi
          </Link>
        </div>
      </header>

      {error ? (
        <div role="alert" className="rounded-2xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
          {error}
        </div>
      ) : null}

      {success ? (
        <div role="status" className="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
          {success}
        </div>
      ) : null}

      <section className="grid gap-4 sm:grid-cols-3">
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Antrean siap</p>
          <p className="mt-2 text-3xl font-bold tabular-nums text-slate-950">{transactions.length}</p>
          <p className="mt-1 text-xs text-slate-500">READY dan PAID</p>
        </div>
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Bahan baku aktif</p>
          <p className="mt-2 text-3xl font-bold tabular-nums text-slate-950">{activeIngredients.length}</p>
          <p className="mt-1 text-xs text-slate-500">Tersedia untuk pemakaian manual</p>
        </div>
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Baris pemakaian</p>
          <p className="mt-2 text-3xl font-bold tabular-nums text-slate-950">{usageLines.length}</p>
          <p className="mt-1 text-xs text-slate-500">Saran resep dan input manual</p>
        </div>
      </section>

      <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
          <div className="min-w-0 flex-1">
            <label htmlFor="ready-transaction" className="text-sm font-semibold text-slate-800">
              Pilih transaksi siap diselesaikan
            </label>
            <select
              id="ready-transaction"
              value={selectedTransactionId}
              onChange={(event) => {
                setSuccess("");
                setSelectedTransactionId(event.target.value);
              }}
              disabled={loading || transactions.length === 0}
              className="mt-2 w-full rounded-xl border border-slate-300 bg-white px-3 py-3 text-sm text-slate-900 outline-none transition focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
            >
              <option value="">Pilih transaksi...</option>
              {transactions.map((transaction) => (
                <option key={transaction.id} value={transaction.id}>
                  {transaction.invoice_number} · {transaction.customer_name || "Pelanggan"} · {money(transaction.total)}
                </option>
              ))}
            </select>
          </div>
          <button
            type="button"
            onClick={() => void loadInitialData()}
            disabled={loading}
            className="rounded-xl border border-slate-300 px-4 py-3 text-sm font-semibold text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
          >
            {loading ? "Memuat..." : "Muat ulang antrean"}
          </button>
        </div>

        {loading ? (
          <p className="mt-5 text-sm text-slate-500">Memuat transaksi dan inventaris...</p>
        ) : transactions.length === 0 ? (
          <div className="mt-5 rounded-2xl border border-dashed border-slate-300 bg-slate-50 p-8 text-center">
            <p className="font-semibold text-slate-800">Tidak ada pesanan yang menunggu penyelesaian.</p>
            <p className="mt-1 text-sm text-slate-500">Pesanan READY dan PAID akan muncul di sini.</p>
          </div>
        ) : selectedTransaction ? (
          <div className="mt-5 grid gap-4 rounded-2xl bg-slate-50 p-4 md:grid-cols-[1.2fr_1fr]">
            <div>
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Invoice</p>
              <p className="mt-1 text-lg font-bold text-slate-950">{selectedTransaction.invoice_number}</p>
              <p className="mt-1 text-sm text-slate-600">{selectedTransaction.customer_name || "Pelanggan umum"}</p>
              <div className="mt-3 flex flex-wrap gap-2">
                <span className="rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800">READY</span>
                <span className="rounded-full bg-blue-100 px-3 py-1 text-xs font-semibold text-blue-800">PAID</span>
                <span className="rounded-full bg-slate-200 px-3 py-1 text-xs font-semibold text-slate-700">{selectedTransaction.sales_channel}</span>
              </div>
            </div>
            <div className="md:text-right">
              <p className="text-xs font-semibold uppercase tracking-wide text-slate-500">Total transaksi</p>
              <p className="mt-1 text-2xl font-bold tabular-nums text-slate-950">{money(selectedTransaction.total)}</p>
              <p className="mt-1 text-sm text-slate-600">{selectedTransaction.items?.length || 0} item</p>
            </div>
          </div>
        ) : null}
      </section>

      {selectedTransaction ? (
        <>
          <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
              <div>
                <h2 className="text-lg font-bold text-slate-950">Saran dari snapshot resep</h2>
                <p className="mt-1 text-sm text-slate-600">
                  Saran menggunakan resep yang tersimpan saat transaksi dibuat, bukan resep terbaru.
                </p>
              </div>
              {loadingSuggestions ? (
                <span className="text-xs font-semibold text-slate-500">Menghitung saran...</span>
              ) : null}
            </div>

            {itemsWithoutSnapshot.length > 0 ? (
              <div className="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                <p className="font-semibold">Item berikut tidak memiliki snapshot resep saat penjualan:</p>
                <ul className="mt-2 list-disc space-y-1 pl-5">
                  {itemsWithoutSnapshot.map((item) => (
                    <li key={item.transaction_item_id}>{item.product_name}</li>
                  ))}
                </ul>
                <p className="mt-2">Catat pemakaian aktual secara manual atau konfirmasi nol pemakaian.</p>
              </div>
            ) : null}

            {usageLines.length === 0 && !loadingSuggestions ? (
              <div className="mt-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-5 text-sm text-slate-600">
                Belum ada saran pemakaian. Anda dapat menambahkan pemakaian manual atau mengonfirmasi bahwa transaksi tidak menggunakan bahan baku.
              </div>
            ) : null}

            <div className="mt-4 space-y-3">
              {usageLines.map((line) => (
                <div key={line.id} className="grid gap-3 rounded-2xl border border-slate-200 p-4 md:grid-cols-[1.2fr_1fr_180px_90px] md:items-center">
                  <div className="min-w-0">
                    <p className="truncate text-sm font-semibold text-slate-900">{line.ingredient_name}</p>
                    <p className="mt-1 text-xs text-slate-500">
                      {line.product_name} · Stok saat ini {quantity(line.current_stock)} {line.unit}
                    </p>
                  </div>
                  <div className="flex items-center gap-2">
                    <span className={line.source === "RECIPE"
                      ? "rounded-full bg-emerald-100 px-2.5 py-1 text-[11px] font-semibold text-emerald-800"
                      : "rounded-full bg-slate-200 px-2.5 py-1 text-[11px] font-semibold text-slate-700"
                    }>
                      {line.source === "RECIPE" ? "Snapshot resep" : "Manual"}
                    </span>
                    <span className="text-xs text-slate-500">{line.unit}</span>
                  </div>
                  <label className="block">
                    <span className="text-xs font-semibold text-slate-600">Jumlah aktual</span>
                    <input
                      type="number"
                      min="0.001"
                      step="0.001"
                      value={line.quantity}
                      onChange={(event) => updateQuantity(line.id, event.target.value)}
                      className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                    />
                  </label>
                  <button
                    type="button"
                    onClick={() => removeUsageLine(line.id)}
                    className="rounded-lg border border-rose-200 px-3 py-2 text-xs font-semibold text-rose-700 transition hover:bg-rose-50"
                  >
                    Hapus
                  </button>
                </div>
              ))}
            </div>
          </section>

          <section className="rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6">
            <div>
              <h2 className="text-lg font-bold text-slate-950">Tambah pemakaian manual</h2>
              <p className="mt-1 text-sm text-slate-600">
                Gunakan untuk item tanpa resep atau koreksi jumlah aktual sebelum finalisasi.
              </p>
            </div>

            <div className="mt-4 grid gap-3 md:grid-cols-[1.2fr_1.2fr_180px_auto] md:items-end">
              <label className="block">
                <span className="text-xs font-semibold text-slate-600">Item transaksi</span>
                <select
                  value={manualItemId}
                  onChange={(event) => setManualItemId(event.target.value)}
                  className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                >
                  <option value="">Pilih item katalog...</option>
                  {catalogItems.map((item) => (
                    <option key={item.id} value={item.id}>
                      {item.product_name_snapshot} · {item.quantity}x {item.temperature || ""}
                    </option>
                  ))}
                </select>
              </label>
              <label className="block">
                <span className="text-xs font-semibold text-slate-600">Bahan baku</span>
                <select
                  value={manualIngredientId}
                  onChange={(event) => setManualIngredientId(event.target.value)}
                  className="mt-1 w-full rounded-lg border border-slate-300 bg-white px-3 py-2.5 text-sm outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                >
                  <option value="">Pilih bahan baku...</option>
                  {activeIngredients.map((ingredient) => (
                    <option key={ingredient.id} value={ingredient.id}>
                      {ingredient.name} · {quantity(ingredient.current_stock)} {ingredient.unit}
                    </option>
                  ))}
                </select>
              </label>
              <label className="block">
                <span className="text-xs font-semibold text-slate-600">Jumlah</span>
                <input
                  type="number"
                  min="0.001"
                  step="0.001"
                  value={manualQuantity}
                  onChange={(event) => setManualQuantity(event.target.value)}
                  className="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2.5 text-sm outline-none focus:border-emerald-600 focus:ring-2 focus:ring-emerald-100"
                />
              </label>
              <button
                type="button"
                onClick={addManualUsage}
                className="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white transition hover:bg-slate-700"
              >
                Tambahkan
              </button>
            </div>
          </section>

          <section className="flex flex-col gap-4 rounded-3xl border border-slate-200 bg-white p-5 shadow-sm sm:flex-row sm:items-center sm:justify-between sm:p-6">
            <div className="max-w-2xl">
              <h2 className="text-lg font-bold text-slate-950">Finalisasi pesanan</h2>
              <p className="mt-1 text-sm leading-6 text-slate-600">
                Sistem mengunci transaksi dan bahan baku, memeriksa stok terbaru, mencatat stock movement,
                menyimpan snapshot pemakaian, lalu mengubah status menjadi COMPLETED secara atomik.
              </p>
              <p className="mt-2 text-xs text-slate-500">
                Jika koneksi terputus setelah server menyimpan transaksi, kirim ulang permintaan yang sama.
                Server akan mengembalikan hasil sebelumnya tanpa mengurangi stok dua kali.
              </p>
            </div>
            <button
              type="button"
              onClick={() => void completeTransaction()}
              disabled={submitting || loadingSuggestions || !suggestionsReady || usageLines.some((line) => !QUANTITY_PATTERN.test(line.quantity) || Number(line.quantity) <= 0)}
              className="shrink-0 rounded-xl bg-emerald-700 px-5 py-3 text-sm font-bold text-white shadow-sm transition hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50"
            >
              {submitting ? "Menyelesaikan..." : "Selesaikan pesanan"}
            </button>
          </section>
        </>
      ) : null}
    </main>
  );
}
