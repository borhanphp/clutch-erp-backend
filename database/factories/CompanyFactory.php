<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Tests share one organization unless they create another on purpose.
            'organization_id' => fn () => Organization::query()->value('id') ?? Organization::factory()->create()->id,
            'name' => fake()->company(),
            'code' => strtoupper(fake()->unique()->lexify('???')),
            'color' => fake()->hexColor(),
            'is_active' => true,
        ];
    }
}
