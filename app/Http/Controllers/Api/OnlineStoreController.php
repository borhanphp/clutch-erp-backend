<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\OnlineStore;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Settings for the selected company's web shop.
 */
class OnlineStoreController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json($this->payload(OnlineStore::forCompany($this->context()->company)));
    }

    public function update(Request $request): JsonResponse
    {
        $this->requireCompanyManager();

        $store = OnlineStore::forCompany($this->context()->company);
        $companyId = $this->companyId();

        $data = $request->validate([
            'is_enabled' => ['required', 'boolean'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('online_stores')->ignore($store->id)],
            'domain' => ['nullable', 'string', 'max:255', 'regex:/^(?!-)[a-z0-9-]+(\.[a-z0-9-]+)+$/i', Rule::unique('online_stores')->ignore($store->id)],
            'tagline' => ['nullable', 'string', 'max:255'],
            'fulfilment_branch_id' => [
                'nullable', 'required_if:is_enabled,true', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $companyId)->where('is_active', true),
            ],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'delivery_charge_inside' => ['required', 'numeric', 'min:0', 'max:100000'],
            'delivery_charge_outside' => ['required', 'numeric', 'min:0', 'max:100000'],
            'free_delivery_over' => ['nullable', 'numeric', 'min:0'],
            'cash_on_delivery' => ['required', 'boolean'],
            'low_stock_threshold' => ['required', 'integer', 'min:0', 'max:1000'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and single dashes only.',
            'domain.regex' => 'Enter a domain like shop.example.com, without https:// or a slash.',
            'fulfilment_branch_id.required_if' => 'Choose the branch that sends out online orders.',
        ]);

        if (isset($data['domain'])) {
            $data['domain'] = strtolower($data['domain']);
        }

        $store->update($data);

        return response()->json($this->payload($store->refresh()));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(OnlineStore $store): array
    {
        $published = Product::query()->forCompany($store->company_id)->where('is_active', true)->where('is_online', true);

        return [
            ...$store->only([
                'id', 'is_enabled', 'slug', 'domain', 'name', 'tagline', 'fulfilment_branch_id', 'contact_phone',
                'contact_email', 'address', 'delivery_charge_inside', 'delivery_charge_outside', 'free_delivery_over',
                'cash_on_delivery', 'low_stock_threshold',
            ]),
            'stats' => [
                'published_products' => (clone $published)->count(),
                'published_without_photos' => (clone $published)->doesntHave('images')->count(),
            ],
        ];
    }
}
