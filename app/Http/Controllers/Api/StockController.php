<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Support\ProductStockQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockController extends Controller
{
    /**
     * Stock levels per product for the branches in scope, with summary figures.
     */
    public function index(Request $request): JsonResponse
    {
        $branchIds = $this->context()->branchIds;

        $query = ProductStockQuery::make($this->companyId(), $branchIds)
            ->where('products.is_active', true)
            ->with(['category:id,name,color', 'unit:id,short_name']);

        ProductStockQuery::applyFilters($query, $request);
        $sort = ProductStockQuery::sort($request);

        $page = $query->orderByRaw("{$sort['column']} {$sort['direction']}")->paginate($this->perPage($request, 25));

        $branchBreakdown = BranchStock::query()
            ->whereIn('branch_id', $branchIds)
            ->whereIn('product_id', $page->getCollection()->pluck('id'))
            ->get(['branch_id', 'product_id', 'quantity', 'avg_cost'])
            ->groupBy('product_id');

        $page->getCollection()->transform(fn ($product) => [
            ...$product->toArray(),
            'branches' => $branchBreakdown->get($product->id, collect())->values(),
        ]);

        return response()->json([
            ...$page->toArray(),
            'summary' => ProductStockQuery::summary($this->companyId(), $branchIds),
        ]);
    }
}
