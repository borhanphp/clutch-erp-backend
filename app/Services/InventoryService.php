<?php

namespace App\Services;

use App\Models\BranchStock;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single entry point for changing on-hand stock.
 *
 * Every change locks the branch stock row, updates quantity and weighted-average
 * cost, and appends an immutable ledger entry.
 */
class InventoryService
{
    /**
     * Post a signed quantity change for a product at a branch.
     *
     * Inbound postings (quantity > 0) with a unit cost re-average the branch cost.
     * Outbound postings are valued at the current average cost.
     */
    public function post(
        int $branchId,
        Product $product,
        string $type,
        float $quantity,
        ?float $unitCost = null,
        ?Model $reference = null,
        ?string $referenceNumber = null,
        ?string $note = null,
    ): StockMovement {
        $quantity = round($quantity, 3);

        if ($quantity == 0.0) {
            throw ValidationException::withMessages(['quantity' => 'Quantity cannot be zero.']);
        }

        return DB::transaction(function () use ($branchId, $product, $type, $quantity, $unitCost, $reference, $referenceNumber, $note): StockMovement {
            $stock = $this->lockStock($branchId, $product->id);

            $currentQuantity = (float) $stock->quantity;
            $currentCost = (float) $stock->avg_cost;
            $newQuantity = round($currentQuantity + $quantity, 3);

            if ($quantity < 0 && $newQuantity < 0 && ! $product->allow_negative_stock) {
                throw ValidationException::withMessages([
                    'items' => sprintf(
                        'Insufficient stock for %s (%s): %s available, %s required.',
                        $product->name,
                        $product->sku,
                        $this->formatQuantity($currentQuantity),
                        $this->formatQuantity(abs($quantity)),
                    ),
                ]);
            }

            if ($quantity > 0) {
                $unitCost ??= $currentCost > 0 ? $currentCost : (float) $product->cost_price;
                $stock->avg_cost = $this->averageCost($currentQuantity, $currentCost, $quantity, $unitCost);
            } else {
                $unitCost = $currentCost > 0 ? $currentCost : (float) $product->cost_price;
            }

            $stock->quantity = $newQuantity;
            $stock->save();

            return StockMovement::query()->create([
                'company_id' => $product->company_id,
                'branch_id' => $branchId,
                'product_id' => $product->id,
                'type' => $type,
                'quantity' => $quantity,
                'unit_cost' => round($unitCost, 4),
                'balance_after' => $newQuantity,
                'reference_type' => $reference?->getMorphClass(),
                'reference_id' => $reference?->getKey(),
                'reference_number' => $referenceNumber,
                'note' => $note,
                'user_id' => auth()->id(),
                'created_at' => now(),
            ]);
        });
    }

    public function availableQuantity(int $branchId, int $productId): float
    {
        return (float) BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->value('quantity');
    }

    public function averageCost(float $currentQuantity, float $currentCost, float $incomingQuantity, float $incomingCost): float
    {
        if ($currentQuantity <= 0) {
            return round($incomingCost, 4);
        }

        $totalQuantity = $currentQuantity + $incomingQuantity;

        return round((($currentQuantity * $currentCost) + ($incomingQuantity * $incomingCost)) / $totalQuantity, 4);
    }

    private function lockStock(int $branchId, int $productId): BranchStock
    {
        BranchStock::query()->firstOrCreate(
            ['branch_id' => $branchId, 'product_id' => $productId],
            ['quantity' => 0, 'avg_cost' => 0],
        );

        return BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function formatQuantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }
}
