<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns reorder-planner lines into purchase orders.
 *
 * Automatic runs only touch products with auto-reorder switched on and a preferred
 * supplier. Lines are grouped into one order per branch and supplier; if an automatic
 * draft for that branch and supplier is still open, new lines are merged into it
 * instead of raising another order.
 */
class AutoReorderService
{
    public function __construct(
        private ReorderPlanner $planner,
        private PurchaseOrderService $purchases,
    ) {}

    /**
     * Raise or top up automatic purchase orders for everything at or below its reorder point.
     *
     * @param  list<int>|null  $branchIds  Defaults to every active branch of the company.
     * @param  list<int>|null  $productIds  Limit the check to these products.
     * @return Collection<int, PurchaseOrder> The orders created or updated.
     */
    public function run(Company $company, ?array $branchIds = null, ?array $productIds = null): Collection
    {
        if (! $company->auto_reorder_enabled) {
            return collect();
        }

        $branchIds ??= $company->branches()->where('is_active', true)->pluck('id')->all();

        if ($productIds === null) {
            $productIds = Product::query()->forCompany($company->id)->where('auto_reorder', true)->pluck('id')->all();
        }

        if ($branchIds === [] || $productIds === []) {
            return collect();
        }

        // One run per company at a time, so two sales finishing together cannot both order the same shortfall.
        return Cache::lock("auto-reorder:{$company->id}", 60)->block(15, function () use ($company, $branchIds, $productIds): Collection {
            $lines = $this->planner->plan($company, $branchIds, $productIds)
                ->filter(fn (array $line): bool => $line['auto_reorder']
                    && $line['stocked']
                    && $line['needs_order']
                    && $line['suggested_quantity'] > 0
                    && $line['supplier'] !== null
                    && $line['supplier']['is_active']);

            return $lines
                ->groupBy(fn (array $line): string => "{$line['branch_id']}:{$line['supplier']['id']}")
                ->map(fn (Collection $group): PurchaseOrder => $this->raise($company, $group, 'auto'))
                ->values();
        });
    }

    /**
     * Create draft orders for lines picked in the reorder planner, one per branch and supplier.
     *
     * @param  list<array{branch_id: int, product_id: int, supplier_id: int, quantity: float}>  $selections
     * @return Collection<int, PurchaseOrder>
     */
    public function createFromSelection(Company $company, array $selections): Collection
    {
        $products = Product::query()->forCompany($company->id)->whereIn('id', array_column($selections, 'product_id'))->get()->keyBy('id');

        $lines = collect($selections)->map(function (array $selection) use ($products): array {
            $product = $products->get($selection['product_id']);

            if ($product === null) {
                throw ValidationException::withMessages(['lines' => 'One of the selected products no longer exists.']);
            }

            return [
                'branch_id' => $selection['branch_id'],
                'product_id' => $product->id,
                'supplier' => ['id' => $selection['supplier_id']],
                'suggested_quantity' => (float) $selection['quantity'],
            ];
        });

        return DB::transaction(fn (): Collection => $lines
            ->groupBy(fn (array $line): string => "{$line['branch_id']}:{$line['supplier']['id']}")
            ->map(fn (Collection $group): PurchaseOrder => $this->raise($company, $group, 'planner'))
            ->values());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $lines  Lines for a single branch and supplier.
     */
    private function raise(Company $company, Collection $lines, string $source): PurchaseOrder
    {
        $branchId = (int) $lines->first()['branch_id'];
        $supplier = Supplier::query()->where('company_id', $company->id)->findOrFail($lines->first()['supplier']['id']);
        $products = Product::query()->whereIn('id', $lines->pluck('product_id'))->get()->keyBy('id');

        return DB::transaction(function () use ($company, $lines, $source, $branchId, $supplier, $products): PurchaseOrder {
            $existing = $source === 'auto'
                ? PurchaseOrder::query()
                    ->forCompany($company->id)
                    ->where('branch_id', $branchId)
                    ->where('supplier_id', $supplier->id)
                    ->where('status', 'draft')
                    ->where('source', 'auto')
                    ->lockForUpdate()
                    ->latest('id')
                    ->first()
                : null;

            /** @var array<int, array{product_id: int, quantity: float, unit_cost: float, tax_rate: float}> $items */
            $items = [];

            foreach ($existing?->items()->get() ?? [] as $item) {
                $items[$item->product_id] = [
                    'product_id' => $item->product_id,
                    'quantity' => $item->quantity,
                    'unit_cost' => $item->unit_cost,
                    'tax_rate' => $item->tax_rate,
                ];
            }

            foreach ($lines as $line) {
                $product = $products->get($line['product_id']);
                $quantity = (float) $line['suggested_quantity'];

                if (isset($items[$product->id])) {
                    // Already on this draft: the planner counted it as on order, so the suggestion is the extra needed.
                    $items[$product->id]['quantity'] = round($items[$product->id]['quantity'] + $quantity, 3);
                } else {
                    $items[$product->id] = [
                        'product_id' => $product->id,
                        'quantity' => $quantity,
                        'unit_cost' => (float) $product->cost_price,
                        'tax_rate' => (float) $product->tax_rate,
                    ];
                }
            }

            $leadTime = (int) ceil((float) ($lines->max('lead_time_days') ?? $supplier->lead_time_days));

            $order = $this->purchases->save($existing, [
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'order_date' => $existing?->order_date?->toDateString() ?? now()->toDateString(),
                'expected_date' => $existing?->expected_date?->toDateString() ?? now()->addDays(max(1, $leadTime))->toDateString(),
                'supplier_reference' => $existing?->supplier_reference,
                'shipping' => $existing?->shipping ?? 0,
                'notes' => $this->notes($existing?->notes, $lines, $products, $source),
                'source' => $source,
                'items' => array_values($items),
            ], $company->id);

            if ($existing === null && $source === 'auto' && $company->auto_po_status === 'ordered') {
                $order = $this->purchases->markOrdered($order);
            }

            return $order;
        });
    }

    /**
     * Keep an audit trail in the order notes of why each line was added.
     *
     * @param  Collection<int, array<string, mixed>>  $lines
     * @param  Collection<int, Product>  $products
     */
    private function notes(?string $current, Collection $lines, Collection $products, string $source): string
    {
        $stamp = now()->format('d M Y H:i');
        $header = $source === 'auto' ? "Auto-reorder {$stamp}" : "Reorder planner {$stamp}";

        $entries = $lines->map(function (array $line) use ($products): string {
            $product = $products->get($line['product_id']);
            $text = "• {$product->sku} +".rtrim(rtrim(number_format((float) $line['suggested_quantity'], 3, '.', ''), '0'), '.');

            if (isset($line['reorder_point'])) {
                $text .= sprintf(
                    ' (position %s ≤ reorder point %s; forecast %s/day, lead time %s days)',
                    rtrim(rtrim(number_format($line['position'], 2, '.', ''), '0'), '.'),
                    rtrim(rtrim(number_format($line['reorder_point'], 2, '.', ''), '0'), '.'),
                    rtrim(rtrim(number_format($line['daily_demand'], 2, '.', ''), '0'), '.'),
                    $line['lead_time_days'],
                );
            }

            return $text;
        })->implode("\n");

        return mb_substr(trim(($current ? $current."\n\n" : '').$header."\n".$entries), -5000);
    }
}
