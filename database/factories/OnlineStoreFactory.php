<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\OnlineStore;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnlineStore>
 */
class OnlineStoreFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'is_enabled' => true,
            'slug' => fake()->unique()->slug(2),
            'name' => fake()->company(),
            'tagline' => fake()->catchPhrase(),
            'contact_phone' => fake()->phoneNumber(),
            'contact_email' => fake()->safeEmail(),
            'delivery_charge_inside' => 60,
            'delivery_charge_outside' => 120,
            'cash_on_delivery' => true,
            'low_stock_threshold' => 5,
        ];
    }

    public function disabled(): static
    {
        return $this->state(['is_enabled' => false]);
    }
}
