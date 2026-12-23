<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use Database\Seeders\PlatformAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class PlatformAdminSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_platform_admin_who_can_sign_in_to_the_admin_panel(): void
    {
        config(['app.platform_admin' => ['name' => 'Owner', 'email' => 'Owner@Example.com', 'password' => 'a-strong-secret']]);

        $this->seed(PlatformAdminSeeder::class);

        $admin = PlatformAdmin::query()->sole();
        $this->assertSame(['Owner', 'owner@example.com'], [$admin->name, $admin->email]);
        $this->assertTrue(Hash::check('a-strong-secret', $admin->password));

        $this->postJson('/api/platform/auth/login', ['email' => 'owner@example.com', 'password' => 'a-strong-secret'])->assertOk();
    }

    public function test_running_it_again_leaves_the_existing_admin_unchanged(): void
    {
        config(['app.platform_admin' => ['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'first-password']]);
        $this->seed(PlatformAdminSeeder::class);

        config(['app.platform_admin.password' => 'second-password']);
        $this->seed(PlatformAdminSeeder::class);

        $this->assertTrue(Hash::check('first-password', PlatformAdmin::query()->sole()->password));
    }

    public function test_it_generates_a_password_when_none_is_set(): void
    {
        config(['app.platform_admin' => ['name' => null, 'email' => 'owner@example.com', 'password' => null]]);

        $this->seed(PlatformAdminSeeder::class);

        $this->assertSame('Platform Admin', PlatformAdmin::query()->sole()->name);
    }

    public function test_it_refuses_to_run_without_an_email(): void
    {
        config(['app.platform_admin.email' => null]);

        $this->expectException(RuntimeException::class);

        $this->seed(PlatformAdminSeeder::class);
    }
}
