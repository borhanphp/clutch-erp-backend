<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\OnlineStore;
use App\Models\Product;
use Illuminate\Database\Seeder;

/**
 * Opens a web shop for each demo company and publishes its active products.
 *
 * Safe to run again, and only touches the demo companies, so real companies are left alone:
 *   php artisan db:seed --class=OnlineStoreDemoSeeder
 */
class OnlineStoreDemoSeeder extends Seeder
{
    /**
     * @var array<string, array{slug: string, tagline: string, branch: string}>
     */
    private const SHOPS = [
        'APX' => ['slug' => 'apex', 'tagline' => 'Phones, tablets and accessories delivered fast', 'branch' => 'PAR'],
        'GLF' => ['slug' => 'greenleaf', 'tagline' => 'Fresh pantry staples to your door', 'branch' => 'BON'],
        'ICH' => ['slug' => 'ironclad', 'tagline' => 'Tools and hardware for the trade', 'branch' => 'GC'],
    ];

    public function run(): void
    {
        foreach (self::SHOPS as $code => $shop) {
            $company = Company::query()->where('code', $code)->first();

            if ($company === null) {
                continue;
            }

            $store = OnlineStore::forCompany($company);
            $store->update([
                'is_enabled' => true,
                'slug' => $shop['slug'],
                'tagline' => $shop['tagline'],
                'fulfilment_branch_id' => Branch::query()->where('company_id', $company->id)->where('code', $shop['branch'])->value('id') ?? $store->fulfilment_branch_id,
                'free_delivery_over' => 5000,
            ]);

            $products = Product::query()->forCompany($company->id)->where('is_active', true)->orderBy('id')->get();

            foreach ($products as $index => $product) {
                $product->update([
                    'is_online' => true,
                    'is_featured' => $index % 4 === 0,
                    'compare_at_price' => $index % 3 === 0 ? round($product->shopPrice() * 1.2, -1) : null,
                ]);
            }
        }
    }
}
