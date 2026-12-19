<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\ProductionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class ProductionSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_global_system_organization_company_and_super_admin(): void
    {
        config(['app.initial_admin' => ['name' => 'Owner', 'email' => 'Owner@Example.com', 'password' => 'a-strong-secret']]);

        $this->seed(ProductionSeeder::class);

        $this->assertSame(['Global System'], Organization::query()->pluck('name')->all());
        $company = Company::query()->sole();
        $this->assertSame(['Global System', 'GL001'], [$company->name, $company->code]);

        $admin = User::query()->sole();
        $this->assertSame('owner@example.com', $admin->email);
        $this->assertSame(Role::SuperAdmin, $admin->role);
        $this->assertTrue(Hash::check('a-strong-secret', $admin->password));

        $this->postJson('/api/auth/login', ['email' => 'owner@example.com', 'password' => 'a-strong-secret'])->assertOk();
    }

    public function test_running_it_again_keeps_what_was_changed_in_the_app(): void
    {
        config(['app.initial_admin' => ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'first-secret']]);
        $this->seed(ProductionSeeder::class);

        Organization::query()->sole()->update(['name' => 'Global System Ltd']);
        User::query()->sole()->update(['password' => 'changed-in-the-app']);
        config(['app.initial_admin.password' => 'other-secret']);

        $this->seed(ProductionSeeder::class);

        $this->assertSame('Global System Ltd', Organization::query()->sole()->name);
        $this->assertSame(1, Company::query()->count());
        $this->assertTrue(Hash::check('changed-in-the-app', User::query()->sole()->password));
    }

    public function test_it_generates_a_password_when_none_is_configured(): void
    {
        config(['app.initial_admin' => ['name' => null, 'email' => 'owner@example.com', 'password' => null]]);

        $this->artisan('db:seed', ['--class' => ProductionSeeder::class, '--force' => true])
            ->expectsOutputToContain('shown only this once')
            ->assertSuccessful();

        $this->assertSame('Administrator', User::query()->sole()->name);
    }

    public function test_it_refuses_to_run_without_an_admin_email(): void
    {
        config(['app.initial_admin.email' => null]);

        $this->expectException(RuntimeException::class);

        $this->seed(ProductionSeeder::class);
    }
}
