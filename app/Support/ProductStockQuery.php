<?php

namespace App\Support;

use App\Models\BranchStock;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Products of a company joined to their on-hand quantity and value across a set of branches.
 */
class ProductStockQuery
{
    /**
     * @param  list<int>  $branchIds
     */
    public static function make(int $companyId, array $branchIds): Builder
    {
        $stock = BranchStock::query()
            ->whereIn('branch_id', $branchIds === [] ? [0] : $branchIds)
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as on_hand, SUM(quantity * avg_cost) as stock_value');

        return Product::query()
            ->forCompany($companyId)
            ->leftJoinSub($stock, 'stock', 'stock.product_id', '=', 'products.id')
            ->select('products.*')
            ->selectRaw('COALESCE(stock.on_hand, 0) as on_hand')
            ->selectRaw('COALESCE(stock.stock_value, 0) as stock_value')
            ->withCasts(['on_hand' => 'float', 'stock_value' => 'float']);
    }

    /**
     * Apply the shared search, category, status and stock filters from the request.
     */
    public static function applyFilters(Builder $query, Request $request): Builder
    {
        return $query
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = '%'.mb_strtolower(addcslashes((string) $request->string('search'), '%_\\')).'%';
                $query->where(function (Builder $q) use ($term): void {
                    $q->whereRaw('LOWER(products.name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(products.sku) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(products.barcode) LIKE ?', [$term]);
                });
            })
            ->when($request->filled('category_id'), fn (Builder $query) => $query->where('products.category_id', $request->integer('category_id')))
            ->when($request->filled('status'), fn (Builder $query) => $query->where('products.is_active', $request->string('status')->toString() === 'active'))
            ->when($request->string('stock')->toString() === 'low', fn (Builder $query) => $query
                ->whereRaw('COALESCE(stock.on_hand, 0) > 0')
                ->whereRaw('COALESCE(stock.on_hand, 0) <= products.reorder_level'))
            ->when($request->string('stock')->toString() === 'out', fn (Builder $query) => $query->whereRaw('COALESCE(stock.on_hand, 0) <= 0'))
            ->when($request->string('stock')->toString() === 'in', fn (Builder $query) => $query->whereRaw('COALESCE(stock.on_hand, 0) > products.reorder_level'));
    }

    /**
     * @return array{column: string, direction: string}
     */
    public static function sort(Request $request): array
    {
        $columns = [
            'name' => 'products.name',
            'sku' => 'products.sku',
            'on_hand' => 'COALESCE(stock.on_hand, 0)',
            'stock_value' => 'COALESCE(stock.stock_value, 0)',
            'sell_price' => 'products.sell_price',
            'created_at' => 'products.created_at',
        ];

        $column = $columns[$request->string('sort')->toString()] ?? 'products.name';
        $direction = $request->string('direction')->toString() === 'desc' ? 'desc' : 'asc';

        return ['column' => $column, 'direction' => $direction];
    }

    /**
     * Headline stock figures for the branches in scope.
     *
     * @param  list<int>  $branchIds
     * @return array{products: int, total_value: float, total_units: float, low_stock: int, out_of_stock: int}
     */
    public static function summary(int $companyId, array $branchIds): array
    {
        $row = self::make($companyId, $branchIds)
            ->where('products.is_active', true)
            ->toBase()
            ->select([])
            ->selectRaw('COUNT(*) as products')
            ->selectRaw('SUM(COALESCE(stock.stock_value, 0)) as total_value')
            ->selectRaw('SUM(COALESCE(stock.on_hand, 0)) as total_units')
            ->selectRaw('SUM(CASE WHEN COALESCE(stock.on_hand, 0) > 0 AND COALESCE(stock.on_hand, 0) <= products.reorder_level THEN 1 ELSE 0 END) as low_stock')
            ->selectRaw('SUM(CASE WHEN COALESCE(stock.on_hand, 0) <= 0 THEN 1 ELSE 0 END) as out_of_stock')
            ->first();

        return [
            'products' => (int) $row->products,
            'total_value' => round((float) $row->total_value, 2),
            'total_units' => round((float) $row->total_units, 3),
            'low_stock' => (int) $row->low_stock,
            'out_of_stock' => (int) $row->out_of_stock,
        ];
    }
}
