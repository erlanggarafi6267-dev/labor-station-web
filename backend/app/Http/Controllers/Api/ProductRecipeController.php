<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Ingredient;
use App\Models\Product;
use App\Models\ProductRecipe;
use App\Models\User;
use App\Support\StockQuantity;
use App\Support\StockCost;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductRecipeController extends Controller
{
    public function show(Request $request, int $productId): JsonResponse
    {
        $actorId = (int) $request->user()->id;

        $result = DB::transaction(function () use ($actorId, $productId): array {
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            $this->assertOwner($actor);

            $product = Product::query()
                ->with([
                    'recipes' => fn ($query) => $query
                        ->with('ingredient:id,name,unit,is_active,average_unit_cost')
                        ->orderBy('temperature_key')
                        ->orderBy('ingredient_id'),
                ])
                ->findOrFail($productId);

            return [
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'temperature_options' => $product->temperature_options ?? [],
                ],
                'recipes' => $product->recipes
                    ->map(fn (ProductRecipe $recipe) => $this->recipePayload($recipe))
                    ->values()
                    ->all(),
            ];
        });

        return response()->json([
            'message' => 'Resep produk berhasil diambil.',
            'data' => $result,
        ]);
    }

    public function update(Request $request, int $productId): JsonResponse
    {
        // Reject non-Owners before validation can reveal ingredient existence.
        $this->authorizeOwnerRequest($request);

        $validated = $request->validate([
            'recipes' => ['present', 'array', 'max:200'],
            'recipes.*.ingredient_id' => [
                'required',
                'integer',
                'min:1',
                'exists:ingredients,id',
            ],
            'recipes.*.temperature_key' => [
                'required',
                'string',
                'in:ALL,HOT,ICED',
            ],
            'recipes.*.quantity_per_unit' => [
                'required',
                'string',
                'regex:/\A\d{1,11}(?:\.\d{1,3})?\z/',
            ],
        ]);

        $normalized = [];
        $ingredientIds = [];
        $uniqueKeys = [];

        foreach ($validated['recipes'] as $index => $line) {
            $quantityMilli = StockQuantity::parse($line['quantity_per_unit']);

            if ($quantityMilli === null || $quantityMilli <= 0) {
                throw ValidationException::withMessages([
                    "recipes.{$index}.quantity_per_unit" => [
                        'Jumlah resep harus lebih besar dari nol dan maksimal 3 angka desimal.',
                    ],
                ]);
            }

            $ingredientId = (int) $line['ingredient_id'];
            $temperatureKey = $line['temperature_key'];
            $uniqueKey = $ingredientId . ':' . $temperatureKey;

            if (isset($uniqueKeys[$uniqueKey])) {
                throw ValidationException::withMessages([
                    'recipes' => [
                        'Bahan baku dan varian temperatur yang sama tidak boleh dicatat dua kali.',
                    ],
                ]);
            }

            $uniqueKeys[$uniqueKey] = true;
            $ingredientIds[$ingredientId] = $ingredientId;
            $normalized[] = [
                'ingredient_id' => $ingredientId,
                'temperature_key' => $temperatureKey,
                'quantity_per_unit' => StockQuantity::format($quantityMilli),
            ];
        }

        usort(
            $normalized,
            fn (array $left, array $right): int =>
                ($left['temperature_key'] <=> $right['temperature_key'])
                ?: ($left['ingredient_id'] <=> $right['ingredient_id'])
        );

        $actorId = (int) $request->user()->id;

        $result = DB::transaction(function () use (
            $actorId,
            $productId,
            $normalized,
            $ingredientIds
        ): array {
            // Consistent write order: actor -> product -> ingredients.
            $actor = User::query()
                ->with('role')
                ->lockForUpdate()
                ->findOrFail($actorId);

            $this->assertOwner($actor);

            $product = Product::query()
                ->lockForUpdate()
                ->findOrFail($productId);

            $temperatureOptions = array_values(array_unique(
                array_map(
                    static fn ($option): string => strtoupper((string) $option),
                    $product->temperature_options ?? []
                )
            ));

            foreach ($normalized as $index => $line) {
                $key = $line['temperature_key'];

                if ($temperatureOptions === []) {
                    if ($key !== 'ALL') {
                        throw ValidationException::withMessages([
                            "recipes.{$index}.temperature_key" => [
                                'Produk tanpa opsi temperatur hanya menggunakan resep ALL.',
                            ],
                        ]);
                    }

                    continue;
                }

                if (!in_array($key, $temperatureOptions, true)) {
                    throw ValidationException::withMessages([
                        "recipes.{$index}.temperature_key" => [
                            'Varian resep harus mengikuti opsi temperatur produk.',
                        ],
                    ]);
                }
            }

            $ingredients = empty($ingredientIds)
                ? collect()
                : Ingredient::query()
                    ->whereIn('id', array_values($ingredientIds))
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            if ($ingredients->count() !== count($ingredientIds)) {
                throw ValidationException::withMessages([
                    'recipes' => ['Satu atau lebih bahan baku tidak ditemukan.'],
                ]);
            }

            foreach ($ingredients as $ingredient) {
                if (!$ingredient->is_active) {
                    throw ValidationException::withMessages([
                        'recipes' => [
                            "Bahan baku {$ingredient->name} tidak aktif dan tidak dapat digunakan dalam resep.",
                        ],
                    ]);
                }
            }

            $before = ProductRecipe::query()
                ->where('product_id', $product->id)
                ->orderBy('temperature_key')
                ->orderBy('ingredient_id')
                ->get()
                ->map(fn (ProductRecipe $recipe) => [
                    'ingredient_id' => $recipe->ingredient_id,
                    'temperature_key' => $recipe->temperature_key,
                    'quantity_per_unit' => $recipe->quantity_per_unit,
                    'unit_snapshot' => $recipe->unit_snapshot,
                ])
                ->values()
                ->all();

            ProductRecipe::query()
                ->where('product_id', $product->id)
                ->delete();

            foreach ($normalized as $line) {
                ProductRecipe::create([
                    'product_id' => $product->id,
                    'ingredient_id' => $line['ingredient_id'],
                    'temperature_key' => $line['temperature_key'],
                    'quantity_per_unit' => $line['quantity_per_unit'],
                    'unit_snapshot' => $ingredients->get($line['ingredient_id'])->unit,
                ]);
            }

            $recipes = ProductRecipe::query()
                ->with('ingredient:id,name,unit,is_active,average_unit_cost')
                ->where('product_id', $product->id)
                ->orderBy('temperature_key')
                ->orderBy('ingredient_id')
                ->get();

            $after = $recipes
                ->map(fn (ProductRecipe $recipe) => [
                    'ingredient_id' => $recipe->ingredient_id,
                    'temperature_key' => $recipe->temperature_key,
                    'quantity_per_unit' => $recipe->quantity_per_unit,
                    'unit_snapshot' => $recipe->unit_snapshot,
                ])
                ->values()
                ->all();

            AuditLog::create([
                'user_id' => $actor->id,
                'action' => 'UPDATE_PRODUCT_RECIPE',
                'entity_type' => 'PRODUCT',
                'entity_id' => $product->id,
                'metadata' => [
                    'product_name' => $product->name,
                    'before' => $before,
                    'after' => $after,
                ],
                'created_at' => now(),
            ]);

            return [
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'temperature_options' => $temperatureOptions,
                ],
                'recipes' => $recipes
                    ->map(fn (ProductRecipe $recipe) => $this->recipePayload($recipe))
                    ->values()
                    ->all(),
            ];
        }, 3);

        return response()->json([
            'message' => 'Resep produk berhasil disimpan. Stok bahan baku tidak berubah.',
            'data' => $result,
        ]);
    }

    private function authorizeOwnerRequest(Request $request): void
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        $this->assertOwner($actor);
    }

    private function assertOwner(User $actor): void
    {
        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat mengatur resep produk.'
            );
        }
    }

    private function recipePayload(ProductRecipe $recipe): array
    {
        $ingredient = $recipe->relationLoaded('ingredient')
            ? $recipe->ingredient
            : null;
        $averageCostRaw = $ingredient?->getRawOriginal('average_unit_cost');
        $unitCostCents = StockCost::parseMoneyCents($averageCostRaw);

        if ($averageCostRaw !== null && $unitCostCents === null) {
            abort(409, 'Cost basis bahan baku tidak valid; estimasi HPP dihentikan sampai data direkonsiliasi.');
        }

        $quantityMilli = StockQuantity::parse((string) $recipe->quantity_per_unit);
        $estimatedCostCents = null;

        if ($unitCostCents !== null && $quantityMilli !== null) {
            try {
                $estimatedCostCents = StockCost::calculateLineCostCents(
                    $quantityMilli,
                    $unitCostCents
                );
            } catch (\OverflowException) {
                $estimatedCostCents = null;
            }
        }

        return [
            'id' => $recipe->id,
            'ingredient_id' => $recipe->ingredient_id,
            'ingredient' => $ingredient
                ? [
                    'id' => $ingredient->id,
                    'name' => $ingredient->name,
                    'unit' => $ingredient->unit,
                    'is_active' => (bool) $ingredient->is_active,
                    'average_unit_cost' => StockCost::formatMoneyCents($unitCostCents),
                ]
                : null,
            'temperature_key' => $recipe->temperature_key,
            'quantity_per_unit' => $recipe->quantity_per_unit,
            'unit_snapshot' => $recipe->unit_snapshot,
            'unit_changed' => $ingredient
                && $recipe->unit_snapshot !== $ingredient->unit,
            'estimated_cost_per_unit' => StockCost::formatMoneyCents($estimatedCostCents),
            'cost_known' => $unitCostCents !== null && $estimatedCostCents !== null,
        ];
    }
}
