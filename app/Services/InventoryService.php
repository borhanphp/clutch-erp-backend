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

    /**
     * On-hand stock not already promised to confirmed orders.
     */
    public function availableQuantity(int $branchId, int $productId): float
    {
        $stock = BranchStock::query()
            ->where('branch_id', $branchId)
            ->where('product_id', $productId)
            ->first(['quantity', 'reserved_quantity']);

        return $stock === null ? 0.0 : round($stock->quantity - $stock->reserved_quantity, 3);
    }

    /**
     * Hold stock for a confirmed order so it cannot be sold to anyone else.
     */
    public function reserve(int $branchId, Product $product, float $quantity): void
    {
        DB::transaction(function () use ($branchId, $product, $quantity): void {
            $stock = $this->lockStock($branchId, $product->id);
            $available = round($stock->quantity - $stock->reserved_quantity, 3);

            if (! $product->allow_negative_stock && $available < $quantity) {
                throw ValidationException::withMessages([
                    'items' => sprintf(
                        'Insufficient stock for %s (%s): %s available, %s required.',
                        $product->name,
                        $product->sku,
                        $this->formatQuantity(max(0, $available)),
                        $this->formatQuantity($quantity),
                    ),
                ]);
            }

            $stock->reserved_quantity = round($stock->reserved_quantity + $quantity, 3);
            $stock->save();
        });
    }

    /**
     * Give back stock held for an order that has shipped or been cancelled.
     */
    public function release(int $branchId, int $productId, float $quantity): void
    {
        DB::transaction(function () use ($branchId, $productId, $quantity): void {
            $stock = $this->lockStock($branchId, $productId);
            $stock->reserved_quantity = max(0, round($stock->reserved_quantity - $quantity, 3));
            $stock->save();
        });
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
