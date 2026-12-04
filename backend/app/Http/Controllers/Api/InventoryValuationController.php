<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Ingredient;
use App\Models\User;
use App\Support\StockCost;
use App\Support\StockQuantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OverflowException;

class InventoryValuationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $actor = User::query()
            ->with('role')
            ->findOrFail($request->user()->id);

        if ($actor->role?->slug !== 'owner') {
            throw new AuthorizationException(
                'Hanya Owner yang dapat melihat valuasi persediaan.'
            );
        }

        $ingredients = Ingredient::query()
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $valuedCount = 0;
        $unvaluedCount = 0;
        $totalValueCents = 0;
        $rows = [];

        foreach ($ingredients as $ingredient) {
            $stockMilli = StockQuantity::parse((string) $ingredient->current_stock);
            $averageCostRaw = $ingredient->getRawOriginal('average_unit_cost');
            $averageCostCents = StockCost::parseMoneyCents($averageCostRaw);

            if ($averageCostRaw !== null && $averageCostCents === null) {
                abort(409, 'Cost basis bahan baku tidak valid; valuasi dihentikan sampai data direkonsiliasi.');
            }

            if ($stockMilli === null) {
                abort(409, 'Saldo bahan baku tidak valid; valuasi dihentikan untuk mencegah laporan yang menyesatkan.');
            }

            try {
                $inventoryValueCents = StockCost::inventoryValueCents(
                    $stockMilli,
                    $averageCostCents
                );
            } catch (OverflowException) {
                abort(409, 'Nilai persediaan melewati batas perhitungan yang aman. Rekonsiliasi cost basis diperlukan.');
            }

            if ($averageCostCents === null) {
                $unvaluedCount++;
            } else {
                $valuedCount++;

                if ($inventoryValueCents === null
                    || $inventoryValueCents > StockCost::MAX_INVENTORY_VALUE_CENTS - $totalValueCents
                ) {
                    abort(409, 'Total nilai persediaan melewati batas perhitungan yang aman.');
                }

                $totalValueCents += $inventoryValueCents;
            }

            $rows[] = [
                'id' => $ingredient->id,
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'current_stock' => $ingredient->current_stock,
                'average_unit_cost' => StockCost::formatMoneyCents($averageCostCents),
                'inventory_value' => $inventoryValueCents === null
                    ? null
                    : StockCost::formatMoneyCents($inventoryValueCents),
                'cost_basis_known' => $averageCostCents !== null,
                'is_active' => (bool) $ingredient->is_active,
            ];
        }

        usort($rows, static function (array $left, array $right): int {
            $leftValue = StockCost::parseInventoryValueCents($left['inventory_value']) ?? -1;
            $rightValue = StockCost::parseInventoryValueCents($right['inventory_value']) ?? -1;

            return ($rightValue <=> $leftValue)
                ?: strcmp($left['name'], $right['name']);
        });

        $totalCount = count($rows);

        return response()->json([
            'message' => 'Valuasi persediaan berhasil dihitung.',
            'data' => [
                'summary' => [
                    'total_ingredients' => $totalCount,
                    'valued_ingredients' => $valuedCount,
                    'unvalued_ingredients' => $unvaluedCount,
                    'valuation_completeness_percent' => $totalCount === 0
                        ? 100
                        : round(($valuedCount / $totalCount) * 100, 1),
                    'total_inventory_value' => StockCost::formatMoneyCents($totalValueCents),
                ],
                'ingredients' => $rows,
            ],
        ]);
    }
}
