<?php

namespace App\Http\Resources\Store;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Category
 */
class ShopCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'color' => $this->color,
            'product_count' => (int) ($this->product_count ?? 0),
            'image' => $this->cover === null ? null : ['url' => $this->cover->url, 'alt' => $this->cover->alt ?: $this->name],
        ];
    }
}
