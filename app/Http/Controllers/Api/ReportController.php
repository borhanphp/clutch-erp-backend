<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    /**
     * Inventory value by branch, by category, and per product.
     */
    public function valuation(): JsonResponse
    {
        $branchIds = $this->context()->branchIds;

        $base = fn () => BranchStock::query()
            ->join('products', 'products.id', '=', 'branch_stocks.product_id')
            ->whereIn('branch_stocks.branch_id', $branchIds)
            ->where('branch_stocks.quantity', '!=', 0)
            ->toBase();

        $byBranch = $base()
            ->join('branches', 'branches.id', '=', 'branch_stocks.branch_id')
            ->groupBy('branches.id', 'branches.name', 'branches.code')
            ->selectRaw('branches.id, branches.name, branches.code, COUNT(*) as skus, SUM(branch_stocks.quantity) as units')
            ->selectRaw('SUM(branch_stocks.quantity * branch_stocks.avg_cost) as cost_value')
            ->selectRaw('SUM(branch_stocks.quantity * products.sell_price) as retail_value')
            ->orderByDesc('cost_value')
            ->get();

        $byCategory = $base()
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->groupBy('categories.id', 'categories.name', 'categories.color')
            ->selectRaw("categories.id, COALESCE(categories.name, 'Uncategorised') as name, COALESCE(categories.color, '#94a3b8') as color")
            ->selectRaw('COUNT(DISTINCT products.id) as skus, SUM(branch_stocks.quantity) as units')
            ->selectRaw('SUM(branch_stocks.quantity * branch_stocks.avg_cost) as cost_value')
            ->selectRaw('SUM(branch_stocks.quantity * products.sell_price) as retail_value')
            ->orderByDesc('cost_value')
            ->get();

        $products = $base()
            ->groupBy('products.id', 'products.name', 'products.sku', 'products.sell_price')
            ->selectRaw('products.id, products.name, products.sku, products.sell_price, SUM(branch_stocks.quantity) as units')
            ->selectRaw('SUM(branch_stocks.quantity * branch_stocks.avg_cost) as cost_value')
            ->selectRaw('SUM(branch_stocks.quantity * products.sell_price) as retail_value')
            ->orderByDesc('cost_value')
            ->get();

        return response()->json([
            'branches' => $this->numeric($byBranch),
            'categories' => $this->numeric($byCategory),
            'products' => $this->numeric($products),
            'totals' => [
                'units' => round($byBranch->sum('units'), 3),
                'cost_value' => round($byBranch->sum('cost_value'), 2),
                'retail_value' => round($byBranch->sum('retail_value'), 2),
            ],
        ]);
    }

    /**
     * Every branch/product at or under its reorder level, with a suggested order quantity.
     */
    public function lowStock(): JsonResponse
    {
        $rows = DB::table('products')
            ->crossJoin('branches')
            ->leftJoin('branch_stocks', function ($join): void {
                $join->on('branch_stocks.product_id', '=', 'products.id')->on('branch_stocks.branch_id', '=', 'branches.id');
            })
            ->where('products.company_id', $this->companyId())
            ->where('products.is_active', true)
            ->where('products.reorder_level', '>', 0)
            ->whereIn('branches.id', $this->context()->branchIds)
            ->whereRaw('COALESCE(branch_stocks.quantity, 0) <= products.reorder_level')
            ->select([
                'products.id as product_id', 'products.name', 'products.sku', 'products.reorder_level',
                'products.reorder_quantity', 'products.cost_price', 'branches.id as branch_id', 'branches.name as branch_name',
            ])
            ->selectRaw('COALESCE(branch_stocks.quantity, 0) as quantity')
            ->orderByRaw('COALESCE(branch_stocks.quantity, 0) / products.reorder_level')
            ->orderBy('products.name')
            ->get()
            ->map(function ($row): array {
                $quantity = (float) $row->quantity;
                $reorderLevel = (float) $row->reorder_level;
                $suggested = (float) $row->reorder_quantity > 0
                    ? (float) $row->reorder_quantity
                    : max(0, $reorderLevel * 2 - $quantity);

                return [
                    'product_id' => $row->product_id,
                    'name' => $row->name,
                    'sku' => $row->sku,
                    'branch_id' => $row->branch_id,
                    'branch_name' => $row->branch_name,
                    'quantity' => $quantity,
                    'reorder_level' => $reorderLevel,
                    'suggested_quantity' => $suggested,
                    'estimated_cost' => round($suggested * (float) $row->cost_price, 2),
                    'severity' => $quantity <= 0 ? 'out' : ($quantity <= $reorderLevel / 2 ? 'critical' : 'low'),
                ];
            });

        return response()->json($rows);
    }

    /**
     * Movement totals by type and by day for a date range.
     */
    public function movements(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $base = fn () => StockMovement::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds)
            ->whereBetween('created_at', [$from, $to])
            ->toBase();

        $byType = $base()
            ->groupBy('type')
            ->selectRaw('type, COUNT(*) as entries, SUM(quantity) as quantity, SUM(quantity * unit_cost) as value')
            ->get();

        $byDay = $base()
            ->groupByRaw('DATE(created_at)')
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('SUM(CASE WHEN quantity > 0 THEN quantity * unit_cost ELSE 0 END) as value_in')
            ->selectRaw('SUM(CASE WHEN quantity < 0 THEN -quantity * unit_cost ELSE 0 END) as value_out')
            ->orderBy('day')
            ->get();

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'by_type' => $this->numeric($byType),
            'by_day' => $this->numeric($byDay),
        ]);
    }

    /**
     * Revenue, cost and margin per product and per customer for fulfilled sales.
     */
    public function sales(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $base = fn () => DB::table('sales_order_items')
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->where('sales_orders.company_id', $this->companyId())
            ->whereIn('sales_orders.branch_id', $this->context()->branchIds)
            ->where('sales_orders.status', 'fulfilled')
            ->whereBetween('sales_orders.fulfilled_at', [$from, $to]);

        $byProduct = $base()
            ->join('products', 'products.id', '=', 'sales_order_items.product_id')
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id, products.name, products.sku, SUM(sales_order_items.quantity) as quantity')
            ->selectRaw('SUM(sales_order_items.line_total) as revenue')
            ->selectRaw('SUM(sales_order_items.quantity * sales_order_items.unit_cost) as cost')
            ->orderByDesc('revenue')
            ->get();

        $byCustomer = $base()
            ->leftJoin('customers', 'customers.id', '=', 'sales_orders.customer_id')
            ->groupBy('customers.id', 'customers.name')
            ->selectRaw("customers.id, COALESCE(customers.name, 'Walk-in') as name, COUNT(DISTINCT sales_orders.id) as orders")
            ->selectRaw('SUM(sales_order_items.line_total) as revenue')
            ->selectRaw('SUM(sales_order_items.quantity * sales_order_items.unit_cost) as cost')
            ->orderByDesc('revenue')
            ->get();

        $revenue = (float) $byProduct->sum('revenue');
        $cost = (float) $byProduct->sum('cost');

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'by_product' => $this->numeric($byProduct),
            'by_customer' => $this->numeric($byCustomer),
            'totals' => [
                'revenue' => round($revenue, 2),
                'cost' => round($cost, 2),
                'profit' => round($revenue - $cost, 2),
                'margin' => $revenue > 0 ? round(($revenue - $cost) / $revenue * 100, 1) : null,
                'orders' => (int) $byCustomer->sum('orders'),
            ],
        ]);
    }

    /**
     * Repair shop performance for a date range: what was received, delivered and earned,
     * the parts used, and what is still open or unpaid right now.
     */
    public function serviceJobs(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $jobs = fn () => DB::table('service_jobs')
            ->where('service_jobs.company_id', $this->companyId())
            ->whereIn('service_jobs.branch_id', $this->context()->branchIds);

        $delivered = $jobs()
            ->where('status', 'delivered')
            ->whereBetween('delivered_at', [$from, $to])
            ->orderByDesc('delivered_at')
            ->get([
                'id', 'number', 'customer_name', 'customer_phone', 'device_brand', 'device_model', 'received_date',
                'delivered_at', 'service_charge', 'parts_total', 'discount', 'total', 'cost_total', 'advance_paid', 'paid_on_delivery', 'paid_later',
            ])
            ->map(function (object $job): array {
                $row = $this->numeric([$job])[0];
                $row['profit'] = round($row['total'] - $row['cost_total'], 2);
                $row['balance_due'] = round($row['total'] - $row['advance_paid'] - $row['paid_on_delivery'] - $row['paid_later'], 2);
                $row['turnaround_days'] = CarbonImmutable::parse($job->received_date)->diffInDays(CarbonImmutable::parse($job->delivered_at)->startOfDay());

                return $row;
            });

        $received = $jobs()->whereBetween('received_date', [$from->toDateString(), $to->toDateString()]);

        $byDay = $jobs()
            ->where('status', 'delivered')
            ->whereBetween('delivered_at', [$from, $to])
            ->groupByRaw('DATE(delivered_at)')
            ->selectRaw('DATE(delivered_at) as day, COUNT(*) as jobs, SUM(total) as revenue, SUM(total - cost_total) as profit')
            ->orderBy('day')
            ->get();

        $byBrand = (clone $received)
            ->where('status', '!=', 'cancelled')
            ->groupBy('device_brand')
            ->selectRaw("device_brand as brand, COUNT(*) as jobs, SUM(CASE WHEN status = 'delivered' THEN total ELSE 0 END) as revenue")
            ->orderByDesc('jobs')
            ->get();

        $partsUsed = DB::table('service_job_items')
            ->join('service_jobs', 'service_jobs.id', '=', 'service_job_items.service_job_id')
            ->join('products', 'products.id', '=', 'service_job_items.product_id')
            ->where('service_jobs.company_id', $this->companyId())
            ->whereIn('service_jobs.branch_id', $this->context()->branchIds)
            ->whereIn('service_jobs.status', ['ready', 'delivered'])
            ->whereBetween('service_jobs.completed_at', [$from, $to])
            ->groupBy('products.id', 'products.name', 'products.sku')
            ->selectRaw('products.id, products.name, products.sku, SUM(service_job_items.quantity) as quantity')
            ->selectRaw('SUM(service_job_items.line_total) as revenue')
            ->selectRaw('SUM(service_job_items.quantity * service_job_items.unit_cost) as cost')
            ->orderByDesc('quantity')
            ->get();

        $unpaid = $jobs()
            ->where('status', 'delivered')
            ->whereRaw('total - advance_paid - paid_on_delivery - paid_later > 0')
            ->orderBy('delivered_at')
            ->select(['id', 'number', 'customer_name', 'customer_phone', 'device_brand', 'device_model', 'delivered_at', 'total'])
            ->selectRaw('total - advance_paid - paid_on_delivery - paid_later as balance_due')
            ->get();

        $revenue = (float) $delivered->sum('total');
        $partsCost = (float) $delivered->sum('cost_total');

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'totals' => [
                'received' => (clone $received)->count(),
                'cancelled' => $jobs()->where('status', 'cancelled')->whereBetween('cancelled_at', [$from, $to])->count(),
                'delivered' => $delivered->count(),
                'revenue' => round($revenue, 2),
                'service_charges' => round((float) $delivered->sum('service_charge'), 2),
                'parts_revenue' => round((float) $delivered->sum('parts_total'), 2),
                'discounts' => round((float) $delivered->sum('discount'), 2),
                'parts_cost' => round($partsCost, 2),
                'profit' => round($revenue - $partsCost, 2),
                'margin' => $revenue > 0 ? round(($revenue - $partsCost) / $revenue * 100, 1) : null,
                'collected' => round(
                    (float) (clone $received)->where('status', '!=', 'cancelled')->sum('advance_paid') + (float) $delivered->sum('paid_on_delivery'),
                    2,
                ),
                'average_turnaround_days' => $delivered->isEmpty() ? null : round($delivered->avg('turnaround_days'), 1),
            ],
            'open' => [
                'received' => $jobs()->where('status', 'received')->count(),
                'in_progress' => $jobs()->where('status', 'in_progress')->count(),
                'ready' => $jobs()->where('status', 'ready')->count(),
                'overdue' => $jobs()->whereIn('status', ['received', 'in_progress'])
                    ->whereNotNull('estimated_delivery_date')
                    ->where('estimated_delivery_date', '<', now()->toDateString())
                    ->count(),
                'unpaid_balances' => round((float) $unpaid->sum('balance_due'), 2),
            ],
            'by_day' => $this->numeric($byDay),
            'by_brand' => $this->numeric($byBrand),
            'parts_used' => $this->numeric($partsUsed),
            'delivered_jobs' => $delivered->values(),
            'unpaid_jobs' => $this->numeric($unpaid),
        ]);
    }

    /**
     * Profit and loss for a date range: what sales and repairs brought in (before tax), what the
     * goods and parts cost, and the running expenses, giving the net profit.
     */
    public function profitLoss(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        [$from, $to] = $this->range($request);
        $branchIds = $this->context()->branchIds;

        $sales = DB::table('sales_orders')
            ->where('company_id', $this->companyId())
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'fulfilled')
            ->whereBetween('fulfilled_at', [$from, $to])
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total), 0) as total, COALESCE(SUM(tax_total), 0) as tax, COALESCE(SUM(cost_total), 0) as cost')
            ->first();

        $repairs = DB::table('service_jobs')
            ->where('company_id', $this->companyId())
            ->whereIn('branch_id', $branchIds)
            ->where('status', 'delivered')
            ->whereBetween('delivered_at', [$from, $to])
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(total), 0) as total, COALESCE(SUM(cost_total), 0) as cost')
            ->first();

        $expenses = DB::table('expenses')
            ->join('expense_categories', 'expense_categories.id', '=', 'expenses.expense_category_id')
            ->where('expenses.company_id', $this->companyId())
            ->whereIn('expenses.branch_id', $branchIds)
            ->whereBetween('expenses.spent_on', [$from->toDateString(), $to->toDateString()])
            ->groupBy('expense_categories.id', 'expense_categories.name')
            ->selectRaw('expense_categories.name, SUM(expenses.amount) as amount')
            ->orderByDesc('amount')
            ->get()
            ->map(fn (object $row): array => ['name' => $row->name, 'amount' => round((float) $row->amount, 2)]);

        $salesRevenue = round((float) $sales->total - (float) $sales->tax, 2);
        $repairRevenue = round((float) $repairs->total, 2);
        $revenue = round($salesRevenue + $repairRevenue, 2);
        $costOfGoods = round((float) $sales->cost + (float) $repairs->cost, 2);
        $grossProfit = round($revenue - $costOfGoods, 2);
        $expenseTotal = round($expenses->sum('amount'), 2);
        $netProfit = round($grossProfit - $expenseTotal, 2);

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'income' => [
                'sales' => $salesRevenue,
                'sales_count' => (int) $sales->count,
                'repairs' => $repairRevenue,
                'repairs_count' => (int) $repairs->count,
                'total' => $revenue,
                'tax_collected' => round((float) $sales->tax, 2),
            ],
            'cost_of_goods' => [
                'sales' => round((float) $sales->cost, 2),
                'repairs' => round((float) $repairs->cost, 2),
                'total' => $costOfGoods,
            ],
            'gross_profit' => $grossProfit,
            'gross_margin' => $revenue > 0 ? round($grossProfit / $revenue * 100, 1) : null,
            'expenses' => ['by_category' => $expenses, 'total' => $expenseTotal],
            'net_profit' => $netProfit,
            'net_margin' => $revenue > 0 ? round($netProfit / $revenue * 100, 1) : null,
        ]);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function range(Request $request): array
    {
        $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $to = $request->filled('date_to') ? CarbonImmutable::parse($request->string('date_to'))->endOfDay() : CarbonImmutable::now()->endOfDay();
        $from = $request->filled('date_from') ? CarbonImmutable::parse($request->string('date_from'))->startOfDay() : $to->subDays(29)->startOfDay();

        return [$from, $to];
    }

    /**
     * Cast numeric-string aggregate columns from the database driver into numbers.
     *
     * @param  iterable<object>  $rows
     * @return list<array<string, mixed>>
     */
    private function numeric(iterable $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $values = (array) $row;

            foreach ($values as $key => $value) {
                if (! in_array($key, ['name', 'sku', 'code', 'day', 'type', 'number', 'brand', 'customer_name', 'customer_phone', 'device_brand', 'device_model', 'received_date', 'delivered_at'], true) && is_string($value) && is_numeric($value)) {
                    $values[$key] = $value + 0;
                }
            }

            $result[] = $values;
        }

        return $result;
    }
}
