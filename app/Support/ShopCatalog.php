<?php

namespace App\Support;

use App\Models\Category;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a shop shows to the public: active, published products in published (or no) categories,
 * with the stock that is free to sell at the shop's dispatching branch.
 */
class ShopCatalog
{
    /**
     * Price the shopper pays, tax included, as a SQL expression.
     */
    public const PRICE_SQL = 'ROUND(products.sell_price * (1 + products.tax_rate / 100), 2)';

    public static function products(OnlineStore $store): Builder
    {
        return Product::query()
            ->forCompany($store->company_id)
            ->where('products.is_active', true)
            ->where('products.is_online', true)
            ->where(fn (Builder $query) => $query
                ->whereNull('products.category_id')
                ->orWhereHas('category', fn (Builder $category) => $category->where('is_online', true)))
            ->leftJoin('branch_stocks as shop_stock', fn ($join) => $join
                ->on('shop_stock.product_id', '=', 'products.id')
                ->where('shop_stock.branch_id', '=', $store->fulfilment_branch_id ?? 0))
            ->select('products.*')
            ->selectRaw('COALESCE(shop_stock.quantity - shop_stock.reserved_quantity, 0) as available')
            ->withCasts(['available' => 'float']);
    }

    public static function categories(OnlineStore $store): Builder
    {
        return Category::query()
            ->forCompany($store->company_id)
            ->where('is_online', true)
            ->withCount(['products as product_count' => fn (Builder $query) => $query
                ->where('products.is_active', true)
                ->where('products.is_online', true)])
            ->orderBy('sort_order')
            ->orderBy('name');
    }

    /**
     * A photo for each category's tile: the first photo of its featured (else any) published product.
     *
     * @param  list<int>  $categoryIds
     * @return array<int, ProductImage>
     */
    public static function categoryCovers(OnlineStore $store, array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        return ProductImage::query()
            ->join('products', 'products.id', '=', 'product_images.product_id')
            ->where('products.company_id', $store->company_id)
            ->where('products.is_active', true)
            ->where('products.is_online', true)
            ->whereIn('products.category_id', $categoryIds)
            ->orderByDesc('products.is_featured')
            ->orderBy('products.id')
            ->orderBy('product_images.sort_order')
            ->orderBy('product_images.id')
            ->select('product_images.*', 'products.category_id as cover_category_id')
            ->get()
            ->unique('cover_category_id')
            ->keyBy('cover_category_id')
            ->all();
    }

    /**
     * Stock label shown to shoppers. Exact counts are only revealed when few are left.
     *
     * @return array{status: string, quantity_left: int|null}
     */
    public static function availability(Product $product, OnlineStore $store): array
    {
        if ($product->allow_negative_stock) {
            return ['status' => 'in_stock', 'quantity_left' => null];
        }

        $available = (float) ($product->available ?? 0);

        return match (true) {
            $available <= 0 => ['status' => 'out_of_stock', 'quantity_left' => 0],
            $available <= $store->low_stock_threshold => ['status' => 'low_stock', 'quantity_left' => (int) floor($available)],
            default => ['status' => 'in_stock', 'quantity_left' => null],
        };
    }
}
