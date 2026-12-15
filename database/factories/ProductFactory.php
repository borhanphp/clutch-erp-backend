<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $cost = fake()->randomFloat(2, 2, 200);

        return [
            'company_id' => Company::factory(),
            'sku' => strtoupper(fake()->unique()->bothify('SKU-####??')),
            'name' => ucwords(fake()->words(3, true)),
            'cost_price' => $cost,
            'sell_price' => round($cost * 1.4, 2),
            'tax_rate' => 10,
            'reorder_level' => 10,
            'reorder_quantity' => 50,
            'is_active' => true,
        ];
    }
}
