<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Support\Forecasting\DemandForecaster;
use App\Support\Forecasting\Forecast;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out, for every product at every branch, when to reorder and how much.
 *
 *   inventory position = on hand + still to arrive on open purchase orders
 *                        − held for confirmed sales orders
 *   reorder point      = forecast demand over the lead time + safety stock
 *                        (never below the product's own reorder level)
 *   safety stock       = z × √(L·σd² + d²·σL²)
 *   order up to        = reorder point + d × cover days
 *
 * where d is forecast daily demand, σd the forecast's out-of-sample error, L the lead
 * time in days and σL its variability, measured from real deliveries when there are enough.
 * A line needs ordering once the inventory position is at or below the reorder point, so
 * goods already on order are never ordered twice.
 */
class ReorderPlanner
{
    /** Movement types that represent real demand for a product. */
    public const DEMAND_TYPES = ['sale', 'service', 'transfer_out'];

    public const LOOKBACK_DAYS = 120;

    public const HORIZON_DAYS = 60;

    public const DEFAULT_LEAD_TIME = 7;

    /** Deliveries needed before a supplier's measured lead time replaces its configured one. */
    private const MIN_DELIVERIES = 3;

    public function __construct(private DemandForecaster $forecaster) {}

    /**
     * Plan replenishment for the given branches.
     *
     * @param  list<int>  $branchIds
     * @param  list<int>|null  $productIds  Limit to these products.
     * @return Collection<int, array<string, mixed>>
     */
    public function plan(Company $company, array $branchIds, ?array $productIds = null, bool $includeHistory = false): Collection
    {
        $today = CarbonImmutable::today();
        $start = $today->subDays(self::LOOKBACK_DAYS);

        $products = Product::query()
            ->forCompany($company->id)
            ->where('is_active', true)
            ->when($productIds !== null, fn ($query) => $query->whereIn('id', $productIds))
            ->with(['unit:id,short_name,allow_decimal', 'preferredSupplier:id,name,lead_time_days,is_active'])
            ->orderBy('name')
            ->get();

        if ($products->isEmpty() || $branchIds === []) {
            return collect();
        }

        $ids = $products->modelKeys();
        $branches = Branch::query()->whereIn('id', $branchIds)->orderBy('name')->get(['id', 'name', 'code']);
        $onHand = $this->onHand($branchIds, $ids);
        $reserved = $this->reserved($branchIds, $ids);
        $onOrder = $this->onOrder($company->id, $branchIds, $ids);
        $history = $this->history($company->id, $branchIds, $ids, $products->where('allow_negative_stock', true)->modelKeys(), $start, $today);
        $leadTimes = $this->observedLeadTimes($company->id);
        $z = DemandForecaster::zScore((float) $company->reorder_service_level);
        $coverDays = max(1, (int) $company->reorder_cover_days);

        $lines = collect();

        foreach ($branches as $branch) {
            foreach ($products as $product) {
                $quantity = $onHand[$branch->id][$product->id] ?? null;
                $incoming = $onOrder[$branch->id][$product->id] ?? 0.0;
                $series = $history[$branch->id][$product->id] ?? null;

                // Skip products this branch has never stocked, ordered or been told to keep.
                if ($quantity === null && $series === null && $incoming == 0.0 && $product->reorder_level <= 0) {
                    continue;
                }

                $held = $reserved[$branch->id][$product->id] ?? 0.0;
                $line = $this->line($product, $branch, (float) $quantity, $incoming, $held, $series, $leadTimes, $z, $coverDays, $today, $includeHistory);
                $line['stocked'] = $quantity !== null || $series !== null || $incoming > 0;
                $lines->push($line);
            }
        }

        return $lines;
    }

    /**
     * @param  array{series: list<float|null>, start: CarbonImmutable}|null  $history
     * @param  array<int, array{mean: float, deviation: float, deliveries: int}>  $leadTimes
     * @return array<string, mixed>
     */
    private function line(
        Product $product,
        Branch $branch,
        float $onHand,
        float $onOrder,
        float $reserved,
        ?array $history,
        array $leadTimes,
        float $z,
        int $coverDays,
        CarbonImmutable $today,
        bool $includeHistory,
    ): array {
        $forecast = $history === null
            ? Forecast::insufficient(0.0, 0, 0, self::HORIZON_DAYS)
            : $this->forecaster->forecast($history['series'], $history['start']->dayOfWeek, self::HORIZON_DAYS);

        $supplier = $product->preferredSupplier;
        [$leadTime, $leadDeviation, $leadSource] = $this->leadTime($product, $leadTimes);

        $daily = $forecast->dailyRate(30);
        $leadDemand = $forecast->demandOver($leadTime);
        $manualLevel = (float) $product->reorder_level;

        if ($forecast->isReliable()) {
            $safetyStock = $z * sqrt($leadTime * $forecast->errorDeviation ** 2 + $daily ** 2 * $leadDeviation ** 2);
            $forecastPoint = $leadDemand + $safetyStock;
            $reorderPoint = max($manualLevel, $forecastPoint);
            $target = $reorderPoint + $daily * $coverDays;
            $basis = $forecastPoint >= $manualLevel ? 'forecast' : 'reorder_level';
        } else {
            // Not enough history to trust a model: fall back to the product's own settings.
            $safetyStock = 0.0;
            $forecastPoint = null;
            $reorderPoint = max($manualLevel, $leadDemand);
            $target = null;
            $basis = $manualLevel >= $leadDemand ? 'reorder_level' : 'early_estimate';
        }

        $position = $onHand + $onOrder - $reserved;
        $needsOrder = $reorderPoint > 0 && $position <= $reorderPoint;
        $allowDecimal = (bool) $product->unit?->allow_decimal;
        $fixedQuantity = (float) $product->reorder_quantity;

        if (! $needsOrder) {
            $suggested = 0.0;
        } elseif ($target === null && $fixedQuantity > 0) {
            // Min/max without a forecast: order the fixed reorder quantity, in as many lots as it takes to clear the reorder point.
            $suggested = $fixedQuantity * max(1, (int) floor(($reorderPoint - $position) / $fixedQuantity) + 1);
        } else {
            // Order up to the target; without a forecast, double the reorder point as the existing reorder report does.
            $target ??= $reorderPoint * 2;
            $suggested = $this->roundQuantity(max($target - $position, $fixedQuantity, $allowDecimal ? 0.001 : 1), $allowDecimal);
        }

        $target ??= $position + $suggested;

        $daysOfCover = $daily > 0 ? max(0.0, $onHand) / $daily : null;
        $reorderInDays = $daily > 0 ? max(0.0, ($position - $reorderPoint) / $daily) : null;

        $status = match (true) {
            $onHand <= 0 && ($daily > 0 || $reorderPoint > 0) => 'out',
            $needsOrder && $daysOfCover !== null && $daysOfCover < $leadTime => 'urgent',
            $needsOrder => 'reorder',
            $reorderInDays !== null && $reorderInDays <= 7 => 'soon',
            default => 'ok',
        };

        $line = [
            'product_id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'unit' => $product->unit?->short_name,
            'allow_decimal' => $allowDecimal,
            'branch_id' => $branch->id,
            'branch_name' => $branch->name,
            'branch_code' => $branch->code,
            'auto_reorder' => $product->auto_reorder,
            'supplier' => $supplier ? ['id' => $supplier->id, 'name' => $supplier->name, 'is_active' => $supplier->is_active] : null,
            'on_hand' => round($onHand, 3),
            'on_order' => round($onOrder, 3),
            'reserved' => round($reserved, 3),
            'position' => round($position, 3),
            'daily_demand' => round($daily, 3),
            'forecast_30' => round($forecast->demandOver(30), 1),
            'lead_time_days' => round($leadTime, 1),
            'lead_time_source' => $leadSource,
            'lead_time_demand' => round($leadDemand, 2),
            'safety_stock' => round($safetyStock, 2),
            'reorder_level' => $manualLevel,
            'reorder_quantity' => (float) $product->reorder_quantity,
            'forecast_reorder_point' => $forecastPoint === null ? null : round($forecastPoint, 2),
            'reorder_point' => round($reorderPoint, 2),
            'reorder_point_basis' => $basis,
            'target_level' => round($target, 2),
            'needs_order' => $needsOrder,
            'suggested_quantity' => $suggested,
            'unit_cost' => (float) $product->cost_price,
            'estimated_cost' => round($suggested * (float) $product->cost_price, 2),
            'days_of_cover' => $daysOfCover === null ? null : round($daysOfCover, 1),
            'stockout_date' => $daysOfCover === null ? null : $today->addDays((int) floor($daysOfCover))->toDateString(),
            'reorder_date' => $reorderInDays === null || $needsOrder ? null : $today->addDays((int) floor($reorderInDays))->toDateString(),
            'status' => $status,
            'method' => $forecast->method,
            'accuracy' => $forecast->accuracy,
            'observations' => $forecast->observations,
            'stockout_days' => $forecast->stockoutDays,
        ];

        if ($includeHistory) {
            $line['forecast'] = $forecast;
            $line['history'] = $history;
            $line['lead_time_deviation'] = round($leadDeviation, 2);
            $line['service_z'] = round($z, 3);
        }

        return $line;
    }

    /**
     * Lead time in days, its variability, and where it came from:
     * the product's own setting, the supplier's measured deliveries, or the supplier's setting.
     *
     * @param  array<int, array{mean: float, deviation: float, deliveries: int}>  $observed
     * @return array{0: float, 1: float, 2: string}
     */
    private function leadTime(Product $product, array $observed): array
    {
        if ($product->lead_time_days !== null && $product->lead_time_days > 0) {
            return [(float) $product->lead_time_days, 0.0, 'product'];
        }

        $supplierId = $product->preferred_supplier_id;

        if ($supplierId !== null && isset($observed[$supplierId]) && $observed[$supplierId]['deliveries'] >= self::MIN_DELIVERIES) {
            return [max(1.0, $observed[$supplierId]['mean']), $observed[$supplierId]['deviation'], 'measured'];
        }

        if ($product->preferredSupplier !== null) {
            return [(float) max(1, $product->preferredSupplier->lead_time_days), 0.0, 'supplier'];
        }

        return [(float) self::DEFAULT_LEAD_TIME, 0.0, 'default'];
    }

    /**
     * @param  list<int>  $branchIds
     * @param  list<int>  $productIds
     * @return array<int, array<int, float>>
     */
    private function reserved(array $branchIds, array $productIds): array
    {
        $result = [];

        DB::table('branch_stocks')
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_id', $productIds)
            ->where('reserved_quantity', '>', 0)
            ->get(['branch_id', 'product_id', 'reserved_quantity'])
            ->each(function (object $row) use (&$result): void {
                $result[$row->branch_id][$row->product_id] = (float) $row->reserved_quantity;
            });

        return $result;
    }

    /**
     * @param  list<int>  $branchIds
     * @param  list<int>  $productIds
     * @return array<int, array<int, float>>
     */
    private function onHand(array $branchIds, array $productIds): array
    {
        $result = [];

        DB::table('branch_stocks')
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_id', $productIds)
            ->get(['branch_id', 'product_id', 'quantity'])
            ->each(function (object $row) use (&$result): void {
                $result[$row->branch_id][$row->product_id] = (float) $row->quantity;
            });

        return $result;
    }

    /**
     * Quantities still to arrive on draft, ordered and partly received purchase orders.
     *
     * @param  list<int>  $branchIds
     * @param  list<int>  $productIds
     * @return array<int, array<int, float>>
     */
    private function onOrder(int $companyId, array $branchIds, array $productIds): array
    {
        $result = [];

        DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.company_id', $companyId)
            ->whereIn('purchase_orders.branch_id', $branchIds)
            ->whereIn('purchase_orders.status', PurchaseOrder::OPEN_STATUSES)
            ->whereIn('purchase_order_items.product_id', $productIds)
            ->groupBy('purchase_orders.branch_id', 'purchase_order_items.product_id')
            ->selectRaw('purchase_orders.branch_id, purchase_order_items.product_id')
            ->selectRaw('SUM(purchase_order_items.quantity - purchase_order_items.received_quantity) as outstanding')
            ->get()
            ->each(function (object $row) use (&$result): void {
                $result[$row->branch_id][$row->product_id] = max(0.0, (float) $row->outstanding);
            });

        return $result;
    }

    /**
     * Daily demand per branch and product from the stock ledger, up to yesterday.
     *
     * The series starts on the first day the product was held at the branch, so the
     * days before it existed are not read as zero demand. Days that began with no stock
     * and saw no demand are marked null (censored): the shop could not have sold any.
     *
     * @param  list<int>  $branchIds
     * @param  list<int>  $productIds
     * @param  list<int>  $allowNegative  Products that can sell below zero, so are never censored.
     * @return array<int, array<int, array{series: list<float|null>, start: CarbonImmutable}>>
     */
    private function history(int $companyId, array $branchIds, array $productIds, array $allowNegative, CarbonImmutable $start, CarbonImmutable $today): array
    {
        $days = (int) $start->diffInDays($today);

        $opening = [];

        DB::table('stock_movements')
            ->whereIn('id', DB::table('stock_movements')
                ->where('company_id', $companyId)
                ->whereIn('branch_id', $branchIds)
                ->whereIn('product_id', $productIds)
                ->where('created_at', '<', $start)
                ->groupBy('branch_id', 'product_id')
                ->selectRaw('MAX(id)'))
            ->get(['branch_id', 'product_id', 'balance_after'])
            ->each(function (object $row) use (&$opening): void {
                $opening[$row->branch_id][$row->product_id] = (float) $row->balance_after;
            });

        /** @var array<int, array<int, list<object>>> $movements */
        $movements = [];

        DB::table('stock_movements')
            ->where('company_id', $companyId)
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_id', $productIds)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $today)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['branch_id', 'product_id', 'type', 'quantity', 'balance_after', 'created_at'])
            ->each(function (object $row) use (&$movements): void {
                $movements[$row->branch_id][$row->product_id][] = $row;
            });

        $negativeAllowed = array_flip($allowNegative);
        $result = [];
        $pairs = [];

        foreach ($opening as $branchId => $products) {
            foreach (array_keys($products) as $productId) {
                $pairs["{$branchId}:{$productId}"] = [$branchId, $productId];
            }
        }

        foreach ($movements as $branchId => $products) {
            foreach (array_keys($products) as $productId) {
                $pairs["{$branchId}:{$productId}"] = [$branchId, $productId];
            }
        }

        foreach ($pairs as [$branchId, $productId]) {
            $rows = $movements[$branchId][$productId] ?? [];
            $hasOpening = isset($opening[$branchId][$productId]);
            $balance = $opening[$branchId][$productId] ?? 0.0;
            $firstDay = $hasOpening ? 0 : (int) $start->diffInDays(CarbonImmutable::parse($rows[0]->created_at)->startOfDay());

            $demand = array_fill(0, $days, 0.0);
            $openingBalance = array_fill(0, $days, null);
            $cursor = 0;

            for ($day = $firstDay; $day < $days; $day++) {
                $openingBalance[$day] = $balance;
                $dayEnd = $start->addDays($day + 1);

                while ($cursor < count($rows) && CarbonImmutable::parse($rows[$cursor]->created_at)->lt($dayEnd)) {
                    $row = $rows[$cursor];

                    if ((float) $row->quantity < 0 && in_array($row->type, self::DEMAND_TYPES, true)) {
                        $demand[$day] += -(float) $row->quantity;
                    }

                    $balance = (float) $row->balance_after;
                    $cursor++;
                }
            }

            $series = [];

            for ($day = $firstDay; $day < $days; $day++) {
                $stockedOut = $openingBalance[$day] <= 0 && $demand[$day] == 0.0 && ! isset($negativeAllowed[$productId]);
                $series[] = $stockedOut ? null : round($demand[$day], 3);
            }

            if ($series !== []) {
                $result[$branchId][$productId] = ['series' => $series, 'start' => $start->addDays($firstDay)];
            }
        }

        return $result;
    }

    /**
     * Mean and spread of days from sending an order to its first delivery, per supplier,
     * over each supplier's ten most recent delivered orders.
     *
     * @return array<int, array{mean: float, deviation: float, deliveries: int}>
     */
    private function observedLeadTimes(int $companyId): array
    {
        $receipts = DB::table('stock_movements')
            ->where('company_id', $companyId)
            ->where('type', 'purchase')
            ->where('reference_type', (new PurchaseOrder)->getMorphClass())
            ->groupBy('reference_id')
            ->selectRaw('reference_id, MIN(created_at) as first_receipt');

        $result = [];

        DB::table('purchase_orders')
            ->joinSub($receipts, 'receipts', 'receipts.reference_id', '=', 'purchase_orders.id')
            ->where('purchase_orders.company_id', $companyId)
            ->whereNotNull('purchase_orders.ordered_at')
            ->orderByDesc('purchase_orders.ordered_at')
            ->get(['purchase_orders.supplier_id', 'purchase_orders.ordered_at', 'receipts.first_receipt'])
            ->groupBy('supplier_id')
            ->each(function (Collection $orders, int|string $supplierId) use (&$result): void {
                $days = $orders->take(10)
                    ->map(fn (object $order): float => max(0.0, CarbonImmutable::parse($order->ordered_at)->diffInSeconds(CarbonImmutable::parse($order->first_receipt)) / 86400))
                    ->values();

                $mean = $days->avg();
                $deviation = $days->count() > 1
                    ? sqrt($days->sum(fn (float $value): float => ($value - $mean) ** 2) / ($days->count() - 1))
                    : 0.0;

                $result[(int) $supplierId] = ['mean' => (float) $mean, 'deviation' => $deviation, 'deliveries' => $days->count()];
            });

        return $result;
    }

    private function roundQuantity(float $quantity, bool $allowDecimal): float
    {
        return $allowDecimal ? round(ceil($quantity * 1000) / 1000, 3) : (float) ceil($quantity - 1e-9);
    }
}
