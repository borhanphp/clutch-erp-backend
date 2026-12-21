<?php

namespace App\Http\Resources\Store;

use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A web order as its shopper sees it: tax-inclusive prices, delivery details and progress.
 * Never exposes costs, margins or staff names.
 *
 * @mixin SalesOrder
 */
class ShopOrderResource extends JsonResource
{
    /** Back-office statuses in shopper terms. */
    private const STATUSES = [
        'draft' => 'placed',
        'confirmed' => 'confirmed',
        'fulfilled' => 'shipped',
        'cancelled' => 'cancelled',
    ];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $items = $this->items->map(function (SalesOrderItem $item): array {
            $image = $item->product?->relationLoaded('images') ? $item->product->images->first() : null;

            return [
                'name' => $item->product?->name,
                'slug' => $item->product?->slug,
                'image' => $image === null ? null : ['url' => $image->url, 'alt' => $image->alt ?: $item->product->name],
                'quantity' => (float) $item->quantity,
                'unit_price' => round($item->unit_price * (1 + $item->tax_rate / 100), 2),
                'line_total' => round($item->line_total * (1 + $item->tax_rate / 100), 2),
            ];
        })->values();

        return [
            'number' => $this->number,
            'status' => self::STATUSES[$this->status] ?? $this->status,
            'placed_at' => $this->created_at?->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'shipped_at' => $this->fulfilled_at?->toIso8601String(),
            'items' => $items,
            'subtotal' => round($this->total - $this->delivery_charge, 2),
            'delivery_charge' => $this->delivery_charge,
            'total' => $this->total,
            'payment_method' => $this->payment_method,
            'delivery' => [
                'zone' => $this->delivery_zone,
                'name' => $this->shipping_name,
                'phone' => $this->shipping_phone,
                'address' => $this->shipping_address,
                'area' => $this->shipping_area,
            ],
            'notes' => $this->notes,
        ];
    }
}
