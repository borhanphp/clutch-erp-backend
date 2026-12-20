<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Organization;
use App\Models\PlatformAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlatformOrganizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_platform_admin_signs_in_with_their_own_account(): void
    {
        PlatformAdmin::factory()->create(['email' => 'root@example.com']);

        $this->postJson('/api/platform/auth/login', ['email' => 'Root@Example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('admin.email', 'root@example.com')
            ->assertJsonStructure(['token']);

        $this->postJson('/api/platform/auth/login', ['email' => 'root@example.com', 'password' => 'wrong'])->assertJsonValidationErrors('email');
        $this->postJson('/api/auth/login', ['email' => 'root@example.com', 'password' => 'password'])->assertJsonValidationErrors('email');
    }

    public function test_platform_and_staff_tokens_only_open_their_own_api(): void
    {
        Sanctum::actingAs(PlatformAdmin::factory()->create());
        $this->getJson('/api/context')->assertUnauthorized();
        $this->getJson('/api/platform/organizations')->assertOk();

        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/platform/organizations')->assertUnauthorized();
    }

    public function test_registering_an_organization_creates_its_company_and_super_admin(): void
    {
        Sanctum::actingAs(PlatformAdmin::factory()->create());

        $response = $this->postJson('/api/platform/organizations', $this->registration())
            ->assertCreated()
            ->assertJsonPath('name', 'Northwind Mobile')
            ->assertJsonPath('currency', 'BDT')
            ->assertJsonPath('companies.0.code', 'NWM')
            ->assertJsonPath('admins.0.email', 'owner@northwind.test')
            ->assertJsonPath('users_count', 1);

        $organization = Organization::query()->findOrFail($response->json('id'));
        $admin = $organization->users()->sole();
        $this->assertSame(Role::SuperAdmin, $admin->role);

        $this->getJson('/api/platform/organizations')->assertOk()->assertJsonPath('data.0.id', $organization->id);
        $this->getJson("/api/platform/organizations/{$organization->id}")->assertOk()->assertJsonPath('companies_count', 1);
        $this->putJson("/api/platform/organizations/{$organization->id}", [...$this->registration(), 'name' => 'Northwind Group'])
            ->assertOk()
            ->assertJsonPath('name', 'Northwind Group');

        $this->postJson('/api/auth/login', ['email' => 'owner@northwind.test', 'password' => 'a-good-password'])->assertOk();
    }

    public function test_a_registration_needs_an_unused_admin_email(): void
    {
        User::factory()->create(['email' => 'owner@northwind.test']);
        Sanctum::actingAs(PlatformAdmin::factory()->create());

        $this->postJson('/api/platform/organizations', $this->registration())->assertJsonValidationErrors('admin_email');
        $this->assertSame(1, Organization::query()->count());
    }

    public function test_organizations_never_see_each_other(): void
    {
        $ours = Organization::factory()->create();
        $theirs = Organization::factory()->create();
        $ourCompany = Company::factory()->create(['organization_id' => $ours->id, 'code' => 'MAIN']);
        $theirCompany = Company::factory()->create(['organization_id' => $theirs->id, 'code' => 'MAIN']);
        $theirBranch = $theirCompany->branches()->create(['name' => 'Their shop', 'code' => 'TS', 'type' => 'store']);
        $theirUser = User::factory()->create(['organization_id' => $theirs->id]);

        Sanctum::actingAs(User::factory()->superAdmin()->create(['organization_id' => $ours->id]));

        $this->getJson('/api/context')->assertOk()
            ->assertJsonPath('organization.id', $ours->id)
            ->assertJsonCount(1, 'companies')
            ->assertJsonPath('companies.0.id', $ourCompany->id);
        $this->getJson('/api/companies')->assertOk()->assertJsonCount(1);
        $this->getJson("/api/companies/{$theirCompany->id}")->assertForbidden();
        $this->getJson('/api/organization')->assertOk()->assertJsonPath('stats.companies', 1)->assertJsonPath('stats.users', 1);
        $this->getJson("/api/users/{$theirUser->id}")->assertNotFound();
        $this->getJson('/api/users')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/branches/{$theirBranch->id}")->assertForbidden();
        $this->getJson('/api/dashboard', ['X-Company-Id' => (string) $theirCompany->id])->assertForbidden();
        $this->postJson('/api/branches', ['company_id' => $ourCompany->id, 'name' => 'Ours', 'code' => 'OS', 'type' => 'store', 'manager_id' => $theirUser->id])
            ->assertJsonValidationErrors('manager_id');

        $this->postJson('/api/companies', ['name' => 'Second', 'code' => 'MAIN'])->assertJsonValidationErrors('code');
        $this->postJson('/api/companies', ['name' => 'Second', 'code' => 'SECOND'])->assertCreated()->assertJsonPath('organization_id', $ours->id);
        $this->postJson('/api/users', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'password1', 'role' => 'company_admin', 'company_ids' => [$theirCompany->id]])
            ->assertJsonValidationErrors('company_ids.0');
    }

    public function test_the_command_creates_a_platform_admin(): void
    {
        $this->artisan('platform:admin', ['email' => 'Root@Example.com'])
            ->expectsOutputToContain('shown only this once')
            ->assertSuccessful();

        $this->assertTrue(PlatformAdmin::query()->where('email', 'root@example.com')->exists());
        $this->artisan('platform:admin', ['email' => 'root@example.com'])->assertFailed();
    }

    /**
     * @return array<string, string>
     */
    private function registration(): array
    {
        return [
            'name' => 'Northwind Mobile',
            'email' => 'hello@northwind.test',
            'currency' => 'bdt',
            'timezone' => 'Asia/Dhaka',
            'company_name' => 'Northwind Mobile',
            'company_code' => 'nwm',
            'admin_name' => 'Nadia Rahman',
            'admin_email' => 'owner@northwind.test',
            'admin_password' => 'a-good-password',
        ];
    }
}
