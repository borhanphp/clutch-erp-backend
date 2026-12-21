<?php

namespace App\Http\Resources\Store;

use App\Models\OnlineStore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public details of a shop: name, contact and delivery terms.
 *
 * @mixin OnlineStore
 */
class ShopResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'slug' => $this->slug,
            'name' => $this->name,
            'tagline' => $this->tagline,
            'currency' => $this->company->currency ?: 'BDT',
            'contact' => [
                'phone' => $this->contact_phone,
                'email' => $this->contact_email,
                'address' => $this->address,
            ],
            'delivery' => [
                'inside_dhaka' => $this->delivery_charge_inside,
                'outside_dhaka' => $this->delivery_charge_outside,
                'free_over' => $this->free_delivery_over,
            ],
            'payment_methods' => array_values(array_filter([
                $this->cash_on_delivery ? 'cash_on_delivery' : null,
            ])),
            // Shoppers can order on the website (otherwise they order by phone or WhatsApp).
            'checkout' => $this->cash_on_delivery && $this->fulfilment_branch_id !== null,
        ];
    }
}
