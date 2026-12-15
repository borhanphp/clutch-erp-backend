<?php

namespace App\Services;

use App\Models\DocumentSequence;
use App\Models\Product;
use App\Models\StockAdjustment;
use Illuminate\Support\Facades\DB;

class StockAdjustmentService
{
    public function __construct(private InventoryService $inventory) {}

    /**
     * Create and immediately post a stock adjustment.
     *
     * @param  array{branch_id: int, reason: string, adjustment_date: string, notes?: ?string, items: list<array{product_id: int, quantity: float, unit_cost?: ?float}>}  $data
     */
    public function create(array $data, int $companyId): StockAdjustment
    {
        return DB::transaction(function () use ($data, $companyId): StockAdjustment {
            $adjustment = StockAdjustment::query()->create([
                'company_id' => $companyId,
                'branch_id' => $data['branch_id'],
                'number' => DocumentSequence::next($companyId, 'ADJ'),
                'reason' => $data['reason'],
                'adjustment_date' => $data['adjustment_date'],
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            $products = Product::query()
                ->whereIn('id', array_column($data['items'], 'product_id'))
                ->get()
                ->keyBy('id');

            $valueChange = 0.0;

            foreach ($data['items'] as $item) {
                $movement = $this->inventory->post(
                    $adjustment->branch_id,
                    $products[$item['product_id']],
                    'adjustment',
                    (float) $item['quantity'],
                    isset($item['unit_cost']) ? (float) $item['unit_cost'] : null,
                    $adjustment,
                    $adjustment->number,
                    ucfirst($data['reason']),
                );

                $adjustment->items()->create([
                    'product_id' => $item['product_id'],
                    'quantity' => $movement->quantity,
                    'unit_cost' => $movement->unit_cost,
                ]);

                $valueChange += $movement->quantity * $movement->unit_cost;
            }

            $adjustment->update(['value_change' => round($valueChange, 2)]);

            return $adjustment->refresh();
        });
    }
}
