<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_log_in_and_fetch_their_profile(): void
    {
        User::factory()->role(Role::SuperAdmin)->create(['email' => 'boss@example.com']);

        $token = $this->postJson('/api/auth/login', ['email' => 'BOSS@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.role', 'super_admin')
            ->assertJsonPath('user.permissions.manage_organization', true)
            ->json('token');

        $this->withToken($token)->getJson('/api/auth/me')->assertOk()->assertJsonPath('email', 'boss@example.com');
    }

    public function test_wrong_password_is_rejected(): void
    {
        User::factory()->create(['email' => 'someone@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'someone@example.com', 'password' => 'nope'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_deactivated_user_cannot_log_in(): void
    {
        User::factory()->create(['email' => 'gone@example.com', 'is_active' => false]);

        $this->postJson('/api/auth/login', ['email' => 'gone@example.com', 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_api_requires_authentication(): void
    {
        $this->getJson('/api/dashboard')->assertUnauthorized();
    }
}
