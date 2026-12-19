<?php

namespace App\Http\Resources\Store;

use App\Http\Middleware\ResolveOnlineStore;
use App\Models\Product;
use App\Models\ProductImage;
use App\Support\ShopCatalog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as shoppers see it. Never exposes cost, supplier or exact stock levels.
 *
 * @mixin Product
 */
class ShopProductResource extends JsonResource
{
    /**
     * Include the full description and every photo (the product page), not just the card fields.
     */
    public bool $detailed = false;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $store = $request->attributes->get(ResolveOnlineStore::ATTRIBUTE);
        $price = $this->shopPrice();
        $compareAt = $this->compare_at_price !== null && $this->compare_at_price > $price ? $this->compare_at_price : null;
        $images = $this->relationLoaded('images') ? $this->images : collect();

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'price' => $price,
            'compare_at_price' => $compareAt,
            'discount_percent' => $compareAt ? (int) round(($compareAt - $price) / $compareAt * 100) : null,
            'unit' => $this->unit?->short_name,
            'is_featured' => $this->is_featured,
            'category' => $this->category ? ['name' => $this->category->name, 'slug' => $this->category->slug] : null,
            'image' => $this->imagePayload($images->first()),
            'availability' => ShopCatalog::availability($this->resource, $store),
            $this->mergeWhen($this->detailed, fn (): array => [
                'sku' => $this->sku,
                'description' => $this->online_description ?: $this->description,
                'images' => $images->map(fn (ProductImage $image): array => $this->imagePayload($image))->values(),
            ]),
        ];
    }

    /**
     * @return array{url: string, alt: string}|null
     */
    private function imagePayload(?ProductImage $image): ?array
    {
        return $image === null ? null : ['url' => $image->url, 'alt' => $image->alt ?: $this->name];
    }
}
