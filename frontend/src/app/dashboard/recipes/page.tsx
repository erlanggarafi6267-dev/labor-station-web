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

type Product = {
  id: number;
  name: string;
  temperature_options: string[] | null;
};

type Ingredient = {
  id: number;
  name: string;
  unit: string;
  current_stock: string | number;
  is_active: boolean;
};

type Recipe = {
  id: number;
  ingredient_id: number;
  ingredient: {
    id: number;
    name: string;
    unit: string;
    is_active: boolean;
    average_unit_cost: string | null;
  } | null;
  temperature_key: "ALL" | "HOT" | "ICED";
  quantity_per_unit: string;
  unit_snapshot: string;
  unit_changed: boolean;
  estimated_cost_per_unit: string | null;
  cost_known: boolean;
};

type RecipeDraft = {
  ingredient_id: string;
  temperature_key: "ALL" | "HOT" | "ICED";
  quantity_per_unit: string;
};

type RecipeResponse = {
  product: Product;
  recipes: Recipe[];
};

type Paginated<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  total: number;
};

function getError(result: ApiError, fallback: string): string {
  if (result.errors) {
    const first = Object.values(result.errors)[0]?.[0];
    if (first) return first;
  }

  return result.message || fallback;
}

function stockNumber(value: number | string): string {
  return new Intl.NumberFormat("id-ID", {
    maximumFractionDigits: 3,
  }).format(Number(value) || 0);
}

function moneyCents(value: string | null): bigint | null {
  if (value === null || !/^\d{1,12}(?:\.\d{1,2})?$/.test(value)) {
    return null;
  }

  const [whole, fraction = ""] = value.split(".");
  return BigInt(whole) * BigInt(100) + BigInt(fraction.padEnd(2, "0"));
}

function moneyLabel(cents: bigint): string {
  const whole = cents / BigInt(100);
  const fraction = String(cents % BigInt(100)).padStart(2, "0");

  return "Rp " + new Intl.NumberFormat("id-ID").format(whole) + "," + fraction;
}

function emptyDraft(temperature: RecipeDraft["temperature_key"]): RecipeDraft {
  return {
    ingredient_id: "",
    temperature_key: temperature,
    quantity_per_unit: "",
  };
}

export default function ProductRecipesPage() {
  const [authChecking, setAuthChecking] = useState(true);
  const [authorized, setAuthorized] = useState(false);
  const [loading, setLoading] = useState(false);
  const [saving, setSaving] = useState(false);

  const [products, setProducts] = useState<Product[]>([]);
  const [ingredients, setIngredients] = useState<Ingredient[]>([]);
  const [selectedProductId, setSelectedProductId] = useState("");
  const [temperatureOptions, setTemperatureOptions] = useState<string[]>([]);
  const [drafts, setDrafts] = useState<RecipeDraft[]>([]);
  const [savedRecipes, setSavedRecipes] = useState<Recipe[]>([]);
  const [unitSnapshotWarning, setUnitSnapshotWarning] = useState(false);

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

  const selectedProduct = useMemo(
    () => products.find((product) => String(product.id) === selectedProductId) || null,
    [products, selectedProductId]
  );

  const activeIngredients = useMemo(
    () => ingredients.filter((ingredient) => ingredient.is_active),
    [ingredients]
  );

  const costSummary = useMemo(() => {
    const byVariant = new Map<
      Recipe["temperature_key"],
      { totalCents: bigint; knownLines: number; totalLines: number }
    >();

    for (const recipe of savedRecipes) {
      const current = byVariant.get(recipe.temperature_key) || {
        totalCents: BigInt(0),
        knownLines: 0,
        totalLines: 0,
      };
      current.totalLines++;

      const lineCents = recipe.cost_known
        ? moneyCents(recipe.estimated_cost_per_unit)
        : null;

      if (lineCents !== null) {
        current.totalCents += lineCents;
        current.knownLines++;
      }

      byVariant.set(recipe.temperature_key, current);
    }

    return Array.from(byVariant.entries()).map(([temperature, summary]) => ({
      temperature,
      ...summary,
      complete: summary.totalLines > 0 && summary.knownLines === summary.totalLines,
    }));
  }, [savedRecipes]);

  const loadRecipe = useCallback(
    async (productId: string) => {
      if (!productId) {
        setDrafts([]);
        setSavedRecipes([]);
        setTemperatureOptions([]);
        setUnitSnapshotWarning(false);
        return;
      }

      setLoading(true);
      setError("");
      setSuccess("");

      try {
        const result = await request<RecipeResponse>(
          "/owner/products/" + productId + "/recipe"
        );
        const data = result.data;

        if (!data) {
          throw new Error("Respons resep produk tidak lengkap.");
        }

        const options = data.product.temperature_options || [];
        setTemperatureOptions(options);
        setUnitSnapshotWarning(data.recipes.some((recipe) => recipe.unit_changed));
        setSavedRecipes(data.recipes);
        setDrafts(
          data.recipes.map((recipe) => ({
            ingredient_id: String(recipe.ingredient_id),
            temperature_key: recipe.temperature_key,
            quantity_per_unit: recipe.quantity_per_unit,
          }))
        );
      } catch (err) {
        setError(err instanceof Error ? err.message : "Gagal memuat resep produk.");
        setDrafts([]);
        setSavedRecipes([]);
      } finally {
        setLoading(false);
      }
    },
    [request]
  );

  useEffect(() => {
    let active = true;

    async function initialize() {
      try {
        const session = await request("/me");
        if (session.user?.role !== "owner") {
          window.location.replace("/dashboard");
          return;
        }

        if (!active) return;
        setAuthorized(true);

        const [productResult, ingredientResult] = await Promise.all([
          request<Paginated<Product>>("/owner/products?status=active&per_page=100"),
          request<{ data?: Ingredient[] }>("/inventory?status=active&per_page=100"),
        ]);

        const productPage = productResult.data as Paginated<Product> | undefined;
        const ingredientPage = ingredientResult.data as { data?: Ingredient[] } | undefined;
        const loadedProducts = productPage?.data || [];
        const loadedIngredients = ingredientPage?.data || [];

        if (!active) return;

        setProducts(loadedProducts);
        setIngredients(loadedIngredients);

        if (loadedProducts.length > 0) {
          const firstId = String(loadedProducts[0].id);
          setSelectedProductId(firstId);
          await loadRecipe(firstId);
        } else {
          setDrafts([]);
        }
      } catch (err) {
        if (active) {
          setError(err instanceof Error ? err.message : "Gagal memuat data resep.");
        }
      } finally {
        if (active) setAuthChecking(false);
      }
    }

    void initialize();

    return () => {
      active = false;
    };
  }, [loadRecipe, request]);

  async function handleProductChange(productId: string) {
    setSelectedProductId(productId);
    await loadRecipe(productId);
  }

  function addRecipeLine() {
    const nextTemperature = temperatureOptions[0] || "ALL";
    setDrafts((current) => [
      ...current,
      emptyDraft(nextTemperature as RecipeDraft["temperature_key"]),
    ]);
  }

  function updateDraft(
    index: number,
    field: keyof RecipeDraft,
    value: string
  ) {
    setDrafts((current) =>
      current.map((entry, rowIndex) =>
        rowIndex === index ? { ...entry, [field]: value } : entry
      )
    );
  }

  function removeDraft(index: number) {
    setDrafts((current) => current.filter((_, rowIndex) => rowIndex !== index));
  }

  async function saveRecipe() {
    if (!selectedProduct || saving) return;

    const duplicatePair = drafts.some((draft, index) =>
      drafts.some(
        (other, otherIndex) =>
          otherIndex !== index &&
          other.ingredient_id !== "" &&
          other.ingredient_id === draft.ingredient_id &&
          other.temperature_key === draft.temperature_key
      )
    );

    if (
      drafts.some(
        (draft) =>
          !draft.ingredient_id ||
          !/^\d{1,11}(?:\.\d{1,3})?$/.test(draft.quantity_per_unit.trim()) ||
          Number(draft.quantity_per_unit) <= 0
      )
    ) {
      setError("Lengkapi bahan, varian temperatur, dan jumlah per satuan yang valid.");
      return;
    }

    if (duplicatePair) {
      setError("Bahan baku yang sama tidak boleh diulang pada varian temperatur yang sama.");
      return;
    }

    setSaving(true);
    setError("");
    setSuccess("");

    try {
      const result = await request<RecipeResponse>(
        "/owner/products/" + selectedProduct.id + "/recipe",
        {
          method: "PUT",
          body: JSON.stringify({
            recipes: drafts.map((draft) => ({
              ingredient_id: Number(draft.ingredient_id),
              temperature_key: draft.temperature_key,
              quantity_per_unit: draft.quantity_per_unit.trim(),
            })),
          }),
        }
      );

      const data = result.data;
      if (data) {
        setTemperatureOptions(data.product.temperature_options || []);
        setUnitSnapshotWarning(data.recipes.some((recipe) => recipe.unit_changed));
        setSavedRecipes(data.recipes);
        setDrafts(
          data.recipes.map((recipe) => ({
            ingredient_id: String(recipe.ingredient_id),
            temperature_key: recipe.temperature_key,
            quantity_per_unit: recipe.quantity_per_unit,
          }))
        );
      }

      setSuccess(
        result.message || "Resep tersimpan. Tidak ada saldo stok yang diubah."
      );
    } catch (err) {
      setError(err instanceof Error ? err.message : "Gagal menyimpan resep produk.");
    } finally {
      setSaving(false);
    }
  }

  if (authChecking) {
    return (
      <main className="min-h-screen bg-[#f5eee6] p-6 text-[#392619]">
        <div className="mx-auto max-w-5xl rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8">
          Memverifikasi sesi Owner...
        </div>
      </main>
    );
  }

  if (!authorized && products.length === 0 && error === "") {
    return (
      <main className="min-h-screen bg-[#f5eee6] p-6 text-[#392619]">
        <div className="mx-auto max-w-2xl rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8">
          <h1 className="text-xl font-black">Resep Produk</h1>
          <p className="mt-2 text-sm text-[#92775f]">
            Fitur ini hanya dapat digunakan oleh Owner.
          </p>
          <Link href="/dashboard" className="mt-5 inline-flex rounded-xl bg-[#543923] px-4 py-2.5 text-sm font-bold text-white">
            Kembali ke dashboard
          </Link>
        </div>
      </main>
    );
  }

  return (
    <main className="min-h-screen bg-[#f5eee6] text-[#392619]">
      <div className="mx-auto max-w-6xl space-y-6 p-4 sm:p-7 lg:p-9">
        <header className="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
          <div>
            <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#9b795b]">
              Product setup / Inventory
            </p>
            <h1 className="mt-2 text-2xl font-black sm:text-3xl">Resep Produk</h1>
            <p className="mt-2 max-w-2xl text-sm text-[#92775f]">
              Atur kebutuhan bahan baku per satu produk. Resep hanya menjadi saran saat Owner menyelesaikan pesanan; jumlah aktual tetap harus dikonfirmasi.
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <Link href="/dashboard/products" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">
              ← Produk
            </Link>
            <Link href="/dashboard/inventory" className="rounded-xl border border-[#d9c6b4] bg-[#fffaf4] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f2e6d9]">
              Inventaris
            </Link>
          </div>
        </header>

        {unitSnapshotWarning && (
          <div role="alert" className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm font-medium text-amber-900">
            Satuan salah satu bahan baku berubah sejak resep disimpan. Periksa kembali jumlah per unit, lalu simpan ulang resep untuk memperbarui snapshot satuan sebelum transaksi dapat diselesaikan.
          </div>
        )}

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

        {products.length === 0 ? (
          <section className="rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-8 text-center">
            <h2 className="text-lg font-black">Belum ada produk aktif</h2>
            <p className="mt-2 text-sm text-[#92775f]">
              Tambahkan produk katalog sebelum mengatur resep.
            </p>
            <Link href="/dashboard/products" className="mt-5 inline-flex rounded-xl bg-[#543923] px-5 py-3 text-sm font-bold text-white">
              Kelola produk
            </Link>
          </section>
        ) : (
          <section className="space-y-5 rounded-2xl border border-[#eadccf] bg-[#fffaf4] p-5 shadow-sm sm:p-7">
            <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(220px,0.7fr)]">
              <label className="space-y-2">
                <span className="text-sm font-bold text-[#69452d]">Pilih produk</span>
                <select
                  value={selectedProductId}
                  onChange={(event) => void handleProductChange(event.target.value)}
                  disabled={loading || saving}
                  className="w-full rounded-xl border border-[#dfcdbb] bg-white px-4 py-3 text-sm outline-none focus:border-[#8b6140] focus:ring-2 focus:ring-[#ead8c6]"
                >
                  {products.map((product) => (
                    <option key={product.id} value={product.id}>
                      {product.name}
                    </option>
                  ))}
                </select>
              </label>

              <div className="rounded-xl bg-[#f4e9dc] p-4">
                <p className="text-xs font-bold uppercase tracking-wide text-[#92775f]">
                  Opsi temperatur
                </p>
                <p className="mt-1 font-extrabold text-[#543923]">
                  {temperatureOptions.length > 0
                    ? temperatureOptions.join(" / ")
                    : "Tidak ada"}
                </p>
                <p className="mt-1 text-xs text-[#92775f]">
                  {temperatureOptions.length > 0
                    ? "Resep diatur terpisah untuk setiap varian."
                    : "Gunakan satu resep ALL untuk semua pesanan produk ini."}
                </p>
              </div>
              <div className="rounded-xl bg-[#e9f1e9] p-4">
                <p className="text-xs font-bold uppercase tracking-wide text-[#54715a]">
                  Estimasi HPP per varian
                </p>
                {costSummary.length === 0 ? (
                  <p className="mt-2 text-sm font-semibold text-[#54715a]">Belum ada resep tersimpan.</p>
                ) : (
                  <div className="mt-2 space-y-2">
                    {costSummary.map((variant) => (
                      <div key={variant.temperature} className="flex items-start justify-between gap-3 border-b border-[#cddfce] pb-2 last:border-0 last:pb-0">
                        <div>
                          <p className="text-xs font-bold text-[#54715a]">{variant.temperature}</p>
                          <p className="mt-1 text-[11px] text-[#54715a]">{variant.knownLines}/{variant.totalLines} bahan terverifikasi</p>
                        </div>
                        <p className="text-right font-black text-[#284c32]">
                          {variant.complete ? moneyLabel(variant.totalCents) : "Belum lengkap"}
                        </p>
                      </div>
                    ))}
                  </div>
                )}
              </div>
            </div>

            <div className="flex flex-col justify-between gap-3 border-t border-[#eadccf] pt-5 sm:flex-row sm:items-center">
              <div>
                <h2 className="text-lg font-black">
                  {selectedProduct?.name || "Detail resep"}
                </h2>
                <p className="mt-1 text-xs text-[#92775f]">
                  {drafts.length} baris resep · Maksimal 3 angka desimal per satuan
                </p>
              </div>
              <button
                type="button"
                onClick={addRecipeLine}
                disabled={loading || saving || activeIngredients.length === 0}
                className="rounded-xl border border-[#cdb59f] px-4 py-2.5 text-sm font-bold text-[#69452d] hover:bg-[#f5eadf] disabled:opacity-50"
              >
                + Tambah bahan
              </button>
            </div>

            {loading ? (
              <div className="rounded-xl bg-[#f7f0e8] p-6 text-sm text-[#92775f]">
                Memuat resep produk...
              </div>
            ) : drafts.length === 0 ? (
              <div className="rounded-xl border border-dashed border-[#d9c6b4] p-7 text-center">
                <h3 className="font-extrabold text-[#69452d]">Belum ada resep</h3>
                <p className="mt-1 text-sm text-[#92775f]">
                  Produk tetap bisa dipakai tanpa resep. Kamu dapat memasukkan pemakaian secara manual saat Owner menyelesaikan pesanan.
                </p>
              </div>
            ) : (
              <div className="space-y-3">
                {drafts.map((draft, index) => (
                  <div key={index} className="grid gap-3 rounded-xl border border-[#eadccf] bg-white p-4 sm:grid-cols-[minmax(0,1.2fr)_minmax(120px,0.7fr)_minmax(130px,0.8fr)_auto]">
                    <label className="space-y-2">
                      <span className="text-xs font-bold text-[#8b735e]">Bahan baku</span>
                      <select
                        value={draft.ingredient_id}
                        onChange={(event) => updateDraft(index, "ingredient_id", event.target.value)}
                        disabled={saving}
                        className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                      >
                        <option value="">Pilih bahan</option>
                        {activeIngredients.map((ingredient) => (
                          <option
                            key={ingredient.id}
                            value={ingredient.id}
                            disabled={drafts.some((other, otherIndex) =>
                              otherIndex !== index &&
                              other.ingredient_id === String(ingredient.id) &&
                              other.temperature_key === draft.temperature_key
                            )}
                          >
                            {ingredient.name} — stok {stockNumber(ingredient.current_stock)} {ingredient.unit}
                          </option>
                        ))}
                      </select>
                    </label>

                    <label className="space-y-2">
                      <span className="text-xs font-bold text-[#8b735e]">Temperatur</span>
                      <select
                        value={draft.temperature_key}
                        onChange={(event) => updateDraft(index, "temperature_key", event.target.value)}
                        disabled={saving || temperatureOptions.length === 0}
                        className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                      >
                        {(temperatureOptions.length > 0 ? temperatureOptions : ["ALL"]).map((option) => (
                          <option key={option} value={option}>{option}</option>
                        ))}
                      </select>
                    </label>

                    <label className="space-y-2">
                      <span className="text-xs font-bold text-[#8b735e]">Jumlah per 1 produk</span>
                      <input
                        required
                        inputMode="decimal"
                        pattern="[0-9]+([.][0-9]{1,3})?"
                        value={draft.quantity_per_unit}
                        onChange={(event) => updateDraft(index, "quantity_per_unit", event.target.value)}
                        placeholder="0.000"
                        disabled={saving}
                        className="w-full rounded-lg border border-[#dfcdbb] bg-white px-3 py-2.5 text-sm outline-none focus:border-[#8b6140]"
                      />
                    </label>

                    <button
                      type="button"
                      disabled={saving}
                      onClick={() => removeDraft(index)}
                      aria-label={"Hapus baris resep " + (index + 1)}
                      className="self-end rounded-lg px-3 py-2.5 text-sm font-bold text-red-700 hover:bg-red-50 disabled:opacity-50"
                    >
                      Hapus
                    </button>
                  </div>
                ))}
              </div>
            )}

            {activeIngredients.length === 0 && (
              <p className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                Belum ada bahan baku aktif. Tambahkan atau aktifkan bahan di halaman inventaris terlebih dahulu.
              </p>
            )}

            <div className="flex flex-col justify-between gap-3 rounded-xl bg-[#f4e9dc] p-4 sm:flex-row sm:items-center">
              <div>
                <p className="text-sm font-extrabold text-[#543923]">Template resep tidak mengubah stok</p>
                <p className="mt-1 max-w-xl text-xs text-[#92775f]">
                  Saldo hanya dikurangi setelah pesanan READY + PAID, ketika Owner meninjau dan mengonfirmasi jumlah aktual di riwayat transaksi.
                </p>
              </div>
              <button
                type="button"
                onClick={() => void saveRecipe()}
                disabled={saving || loading || !selectedProduct}
                className="rounded-xl bg-[#543923] px-6 py-3 text-sm font-extrabold text-white shadow-sm transition hover:bg-[#69452d] disabled:cursor-not-allowed disabled:opacity-50"
              >
                {saving ? "Menyimpan..." : "Simpan resep"}
              </button>
            </div>
          </section>
        )}
      </div>
    </main>
  );
}
