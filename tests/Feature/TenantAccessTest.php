<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class TenantAccessTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
    }

    public function test_context_lists_only_assigned_companies_and_branches(): void
    {
        Company::factory()->has(Branch::factory())->create();
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->getJson('/api/context')
            ->assertOk()
            ->assertJsonCount(1, 'companies')
            ->assertJsonPath('companies.0.id', $this->company->id)
            ->assertJsonCount(1, 'companies.0.branches')
            ->assertJsonPath('companies.0.branches.0.id', $this->store->id);
    }

    public function test_staff_cannot_select_a_branch_they_are_not_assigned_to(): void
    {
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->tenantJson('GET', '/api/stock', branch: $this->warehouse)->assertForbidden();
        $this->tenantJson('GET', '/api/stock', branch: $this->store)->assertOk();
    }

    public function test_branch_directory_lists_every_company_branch_for_transfer_destinations(): void
    {
        Company::factory()->has(Branch::factory())->create();
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->tenantJson('GET', '/api/branch-directory', branch: $this->store)
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissingPath('data.0.phone');
    }

    public function test_requests_without_a_company_header_use_the_alphabetically_first_company(): void
    {
        $this->company->update(['name' => 'Zenith Supplies']);
        $first = Company::factory()->has(Branch::factory())->create(['name' => 'Acme Traders']);
        $this->actingAsRole(Role::SuperAdmin);

        $this->getJson('/api/branch-directory')
            ->assertOk()
            ->assertJsonPath('data.0.company_id', $first->id);
    }

    public function test_user_cannot_select_another_company(): void
    {
        $other = Company::factory()->create();
        $this->actingAsRole(Role::CompanyAdmin);

        $this->json('GET', '/api/dashboard', [], ['X-Company-Id' => (string) $other->id])->assertForbidden();
    }

    public function test_company_admin_sees_every_branch_of_their_company(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);

        $this->getJson('/api/branches')->assertOk()->assertJsonCount(2);
    }

    public function test_products_from_another_company_cannot_be_used_on_documents(): void
    {
        $foreignProduct = $this->product(['company_id' => Company::factory()->create()->id]);
        $supplier = Supplier::factory()->for($this->company)->create();
        $this->actingAsRole(Role::BranchManager, [$this->warehouse]);

        $this->tenantJson('POST', '/api/purchase-orders', [
            'branch_id' => $this->warehouse->id,
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $foreignProduct->id, 'quantity' => 1, 'unit_cost' => 5]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.product_id');
    }

    public function test_staff_cannot_post_stock_adjustments(): void
    {
        $product = $this->product();
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->tenantJson('POST', '/api/adjustments', [
            'branch_id' => $this->store->id,
            'reason' => 'found',
            'adjustment_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 3]],
        ])->assertForbidden();
    }

    public function test_company_admin_cannot_create_super_admins(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);

        $this->postJson('/api/users', [
            'name' => 'Sneaky',
            'email' => 'sneaky@example.com',
            'password' => 'password123',
            'role' => 'super_admin',
        ])->assertUnprocessable()->assertJsonValidationErrors('role');
    }
}
