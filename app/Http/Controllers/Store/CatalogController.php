<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ResolveOnlineStore;
use App\Http\Resources\Store\ShopCategoryResource;
use App\Http\Resources\Store\ShopProductResource;
use App\Models\Category;
use App\Models\OnlineStore;
use App\Support\ShopCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The public, read-only catalogue of one company's shop.
 */
class CatalogController extends Controller
{
    private const RELATIONS = ['category:id,name,slug', 'unit:id,short_name', 'images'];

    public function categories(Request $request): AnonymousResourceCollection
    {
        $store = $this->shop($request);
        $categories = ShopCatalog::categories($store)->get();
        $covers = ShopCatalog::categoryCovers($store, $categories->pluck('id')->all());

        $categories->each(fn (Category $category) => $category->setAttribute('cover', $covers[$category->id] ?? null));

        return ShopCategoryResource::collection($categories);
    }

    public function products(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', 'in:featured,newest,price_asc,price_desc,name'],
            'in_stock' => ['nullable', 'boolean'],
            'featured' => ['nullable', 'boolean'],
            'on_sale' => ['nullable', 'boolean'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
        ]);

        $query = ShopCatalog::products($this->shop($request))
            ->with(self::RELATIONS)
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm((string) $request->string('search'));
                $query->where(fn (Builder $q) => $q
                    ->whereRaw('LOWER(products.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(products.sku) LIKE ?', [$term]));
            })
            ->when($request->filled('category'), fn (Builder $query) => $query
                ->whereHas('category', fn (Builder $category) => $category->where('slug', $request->string('category')->toString())))
            ->when($request->boolean('featured'), fn (Builder $query) => $query->where('products.is_featured', true))
            ->when($request->boolean('on_sale'), fn (Builder $query) => $query->whereRaw('products.compare_at_price > '.ShopCatalog::PRICE_SQL))
            ->when($request->boolean('in_stock'), fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('products.allow_negative_stock', true)
                ->orWhereRaw('COALESCE(shop_stock.quantity - shop_stock.reserved_quantity, 0) > 0')))
            ->when($request->filled('min_price'), fn (Builder $query) => $query->whereRaw(ShopCatalog::PRICE_SQL.' >= ?', [$request->float('min_price')]))
            ->when($request->filled('max_price'), fn (Builder $query) => $query->whereRaw(ShopCatalog::PRICE_SQL.' <= ?', [$request->float('max_price')]));

        match ($request->string('sort')->toString() ?: 'featured') {
            'newest' => $query->orderByDesc('products.created_at'),
            'price_asc' => $query->orderByRaw(ShopCatalog::PRICE_SQL.' asc'),
            'price_desc' => $query->orderByRaw(ShopCatalog::PRICE_SQL.' desc'),
            'name' => $query->orderBy('products.name'),
            default => $query->orderByDesc('products.is_featured')
                ->orderByRaw('CASE WHEN COALESCE(shop_stock.quantity - shop_stock.reserved_quantity, 0) > 0 OR products.allow_negative_stock THEN 0 ELSE 1 END')
                ->orderBy('products.name'),
        };

        return ShopProductResource::collection(
            $query->orderBy('products.id')->paginate($request->integer('per_page', 24))->withQueryString()
        );
    }

    public function product(Request $request, string $slug): JsonResource
    {
        $store = $this->shop($request);

        $product = ShopCatalog::products($store)
            ->with(self::RELATIONS)
            ->where('products.slug', $slug)
            ->firstOrFail();

        $related = ShopCatalog::products($store)
            ->with(self::RELATIONS)
            ->whereKeyNot($product->id)
            ->when($product->category_id, fn (Builder $query) => $query->where('products.category_id', $product->category_id))
            ->orderByDesc('products.is_featured')
            ->orderBy('products.name')
            ->limit(8)
            ->get();

        $resource = new ShopProductResource($product);
        $resource->detailed = true;

        return $resource->additional([
            'related' => ShopProductResource::collection($related),
        ]);
    }

    private function shop(Request $request): OnlineStore
    {
        return $request->attributes->get(ResolveOnlineStore::ATTRIBUTE);
    }
}
