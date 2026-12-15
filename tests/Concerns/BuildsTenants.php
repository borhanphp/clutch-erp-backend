<?php

namespace Tests\Concerns;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

trait BuildsTenants
{
    protected Company $company;

    protected Branch $warehouse;

    protected Branch $store;

    protected function setUpTenant(): void
    {
        $this->company = Company::factory()->create();
        $this->warehouse = Branch::factory()->for($this->company)->create(['type' => 'warehouse', 'code' => 'WH']);
        $this->store = Branch::factory()->for($this->company)->create(['type' => 'store', 'code' => 'ST']);
    }

    /**
     * @param  list<Branch>  $branches
     */
    protected function actingAsRole(Role $role, array $branches = []): User
    {
        $user = User::factory()->role($role)->create();

        if ($role === Role::CompanyAdmin) {
            $user->companies()->attach($this->company->id);
        }

        if ($branches !== []) {
            $user->branches()->attach(array_map(fn (Branch $branch): int => $branch->id, $branches));
        }

        Sanctum::actingAs($user);

        return $user;
    }

    protected function product(array $attributes = []): Product
    {
        return Product::factory()->for($this->company)->create($attributes);
    }

    protected function stockUp(Branch $branch, Product $product, float $quantity, float $unitCost): void
    {
        app(InventoryService::class)->post($branch->id, $product, 'opening', $quantity, $unitCost);
    }

    /**
     * Send a request scoped to the tenant company and, optionally, a branch.
     */
    protected function tenantJson(string $method, string $uri, array $data = [], ?Branch $branch = null): TestResponse
    {
        $headers = ['X-Company-Id' => (string) $this->company->id];

        if ($branch !== null) {
            $headers['X-Branch-Id'] = (string) $branch->id;
        }

        return $this->json($method, $uri, $data, $headers);
    }
}
