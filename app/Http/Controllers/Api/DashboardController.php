<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Support\ProductStockQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $companyId = $this->companyId();
        $branchIds = $this->context()->branchIds;
        $now = CarbonImmutable::now();
        $monthStart = $now->startOfMonth();
        $previousMonthStart = $monthStart->subMonth();
        $previousMonthSameDay = $previousMonthStart->addDays($now->day - 1)->setTimeFrom($now)->min($monthStart);

        $sales = fn (): Builder => SalesOrder::query()
            ->forCompany($companyId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'fulfilled');

        $salesThisMonth = (clone $sales())->where('fulfilled_at', '>=', $monthStart);
        $salesPreviousMonth = (clone $sales())->whereBetween('fulfilled_at', [$previousMonthStart, $previousMonthSameDay]);

        $revenue = (float) $salesThisMonth->sum('total');
        $cost = (float) (clone $sales())->where('fulfilled_at', '>=', $monthStart)->sum('cost_total');
        $previousRevenue = (float) $salesPreviousMonth->sum('total');

        $purchases = fn (CarbonImmutable $from, CarbonImmutable $to): float => (float) StockMovement::query()
            ->forCompany($companyId)
            ->whereIn('branch_id', $branchIds)
            ->where('type', 'purchase')
            ->whereBetween('created_at', [$from, $to])
            ->sum(DB::raw('quantity * unit_cost'));

        $stock = ProductStockQuery::summary($companyId, $branchIds);

        return response()->json([
            'kpis' => [
                'stock_value' => $stock['total_value'],
                'total_units' => $stock['total_units'],
                'products' => $stock['products'],
                'low_stock' => $stock['low_stock'],
                'out_of_stock' => $stock['out_of_stock'],
                'revenue_month' => round($revenue, 2),
                'revenue_previous' => round($previousRevenue, 2),
                'gross_margin_month' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 1) : null,
                'orders_month' => (clone $sales())->where('fulfilled_at', '>=', $monthStart)->count(),
                'purchases_month' => round($purchases($monthStart, $now), 2),
                'purchases_previous' => round($purchases($previousMonthStart, $previousMonthSameDay), 2),
            ],
            'pending' => [
                'purchase_orders' => PurchaseOrder::query()->forCompany($companyId)->whereIn('branch_id', $branchIds)->whereIn('status', ['ordered', 'partial'])->count(),
                'sales_orders' => SalesOrder::query()->forCompany($companyId)->whereIn('branch_id', $branchIds)->whereIn('status', ['draft', 'confirmed'])->count(),
                'incoming_transfers' => StockTransfer::query()->forCompany($companyId)->whereIn('to_branch_id', $branchIds)->where('status', 'in_transit')->count(),
            ],
            'trend' => $this->trend($companyId, $branchIds, $now),
            'top_products' => $this->topProducts($companyId, $branchIds, $now),
            'categories' => $this->categoryBreakdown($branchIds),
            'branches' => $this->branchBreakdown($branchIds),
            'low_stock_items' => $this->lowStockItems($companyId, $branchIds),
            'recent_movements' => StockMovement::query()
                ->forCompany($companyId)
                ->whereIn('branch_id', $branchIds)
                ->with(['product:id,name,sku', 'branch:id,name,code', 'user:id,name'])
                ->latest('created_at')
                ->latest('id')
                ->limit(8)
                ->get(),
        ]);
    }

    /**
     * Daily revenue and purchase value for the last 30 days, gap-filled.
     *
     * @param  list<int>  $branchIds
     * @return list<array{date: string, sales: float, purchases: float}>
     */
    private function trend(int $companyId, array $branchIds, CarbonImmutable $now): array
    {
        $from = $now->subDays(29)->startOfDay();

        $sales = SalesOrder::query()
            ->forCompany($companyId)
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'fulfilled')
            ->where('fulfilled_at', '>=', $from)
            ->groupByRaw('DATE(fulfilled_at)')
            ->selectRaw('DATE(fulfilled_at) as day, SUM(total) as value')
            ->pluck('value', 'day');

        $purchases = StockMovement::query()
            ->forCompany($companyId)
            ->whereIn('branch_id', $branchIds)
            ->where('type', 'purchase')
            ->where('created_at', '>=', $from)
            ->groupByRaw('DATE(created_at)')
            ->selectRaw('DATE(created_at) as day, SUM(quantity * unit_cost) as value')
            ->pluck('value', 'day');

        $series = [];

        for ($day = $from; $day <= $now; $day = $day->addDay()) {
            $key = $day->toDateString();
            $series[] = [
                'date' => $key,
                'sales' => round((float) ($sales[$key] ?? 0), 2),
                'purchases' => round((float) ($purchases[$key] ?? 0), 2),
            ];
        }

        return $series;
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function topProducts(int $companyId, array $branchIds, CarbonImmutable $now): array
    {
        return DB::table('sales_order_items')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->join('products', 'products.id', '=', 'sales_order_items.product_id')
            ->where('sales_orders.company_id', $companyId)
            ->whereIn('sales_orders.branch_id', $branchIds)
            ->where('sales_orders.status', 'fulfilled')
            ->where('sales_orders.fulfilled_at', '>=', $now->subDays(30))
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id, products.name, products.sku, SUM(sales_order_items.quantity) as quantity, SUM(sales_order_items.line_total) as revenue')
            ->orderByDesc('revenue')
            ->limit(6)
            ->get()
            ->map(fn ($row): array => [
                'id' => $row->id,
                'name' => $row->name,
                'sku' => $row->sku,
                'quantity' => (float) $row->quantity,
                'revenue' => round((float) $row->revenue, 2),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function categoryBreakdown(array $branchIds): array
    {
        return BranchStock::query()
            ->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->whereIn('branch_stocks.branch_id', $branchIds)
            ->groupBy('categories.id', 'categories.name', 'categories.color')
            ->selectRaw("categories.id, COALESCE(categories.name, 'Uncategorised') as name, COALESCE(categories.color, '#94a3b8') as color")
            ->selectRaw('SUM(branch_stocks.quantity * branch_stocks.avg_cost) as value')
            ->orderByDesc('value')
            ->toBase()
            ->get()
            ->map(fn ($row): array => ['id' => $row->id, 'name' => $row->name, 'color' => $row->color, 'value' => round((float) $row->value, 2)])
            ->filter(fn (array $row): bool => $row['value'] > 0)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function branchBreakdown(array $branchIds): array
    {
        $values = BranchStock::query()
            ->whereIn('branch_id', $branchIds)
            ->groupBy('branch_id')
            ->selectRaw('branch_id, SUM(quantity * avg_cost) as value, SUM(quantity) as units')
            ->get()
            ->keyBy('branch_id');

        return Branch::query()
            ->whereIn('id', $branchIds)
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'type'])
            ->map(fn (Branch $branch): array => [
                ...$branch->only(['id', 'name', 'code', 'type']),
                'value' => round((float) ($values[$branch->id]->value ?? 0), 2),
                'units' => round((float) ($values[$branch->id]->units ?? 0), 3),
            ])
            ->all();
    }

    /**
     * @param  list<int>  $branchIds
     * @return list<array<string, mixed>>
     */
    private function lowStockItems(int $companyId, array $branchIds): array
    {
        return ProductStockQuery::make($companyId, $branchIds)
            ->where('products.is_active', true)
            ->where('products.reorder_level', '>', 0)
            ->whereRaw('COALESCE(stock.on_hand, 0) <= products.reorder_level')
            ->orderByRaw('COALESCE(stock.on_hand, 0) / products.reorder_level asc')
            ->with('unit:id,short_name')
            ->limit(6)
            ->get(['products.id', 'products.name', 'products.sku', 'products.reorder_level', 'products.unit_id'])
            ->toArray();
    }
}
