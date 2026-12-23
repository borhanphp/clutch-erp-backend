<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Company;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class BrandingImagesTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        Storage::fake('public');
    }

    public function test_a_company_admin_can_upload_replace_and_remove_the_company_logo(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);

        $first = $this->postJson("/api/companies/{$this->company->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 400, 400)])
            ->assertOk()
            ->assertJsonMissingPath('logo_path');
        $firstPath = $this->company->fresh()->logo_path;
        Storage::disk('public')->assertExists($firstPath);
        $this->assertStringEndsWith($firstPath, $first->json('logo_url'));

        $this->postJson("/api/companies/{$this->company->id}/logo", ['logo' => UploadedFile::fake()->image('new.jpg', 300, 300)])->assertOk();
        $secondPath = $this->company->fresh()->logo_path;
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        $this->getJson('/api/context')->assertOk()->assertJsonPath('companies.0.logo_url', Storage::disk('public')->url($secondPath));

        $this->deleteJson("/api/companies/{$this->company->id}/logo")->assertOk()->assertJsonPath('logo_url', null);
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_logo_uploads_must_be_small_raster_images(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);

        $this->postJson("/api/companies/{$this->company->id}/logo", ['logo' => UploadedFile::fake()->create('logo.svg', 5, 'image/svg+xml')])
            ->assertJsonValidationErrors('logo');
        $this->postJson("/api/companies/{$this->company->id}/logo", ['logo' => UploadedFile::fake()->image('big.png', 400, 400)->size(3000)])
            ->assertJsonValidationErrors('logo');
    }

    public function test_staff_and_admins_of_other_companies_cannot_change_a_logo(): void
    {
        $other = Company::factory()->create();
        $this->actingAsRole(Role::CompanyAdmin);

        $this->postJson("/api/companies/{$other->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)])->assertForbidden();

        $this->actingAsRole(Role::Staff, [$this->store]);
        $this->postJson("/api/companies/{$this->company->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)])->assertForbidden();
    }

    public function test_deleting_a_company_deletes_its_logo_file(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $company = Company::factory()->create();

        $this->postJson("/api/companies/{$company->id}/logo", ['logo' => UploadedFile::fake()->image('logo.png', 200, 200)])->assertOk();
        $path = $company->fresh()->logo_path;

        $this->deleteJson("/api/companies/{$company->id}")->assertOk();
        Storage::disk('public')->assertMissing($path);
    }

    public function test_users_can_upload_and_remove_their_profile_picture(): void
    {
        $user = $this->actingAsRole(Role::Staff, [$this->store]);

        $response = $this->postJson('/api/auth/avatar', ['avatar' => UploadedFile::fake()->image('me.jpg', 500, 500)])->assertOk();
        $path = $user->fresh()->avatar_path;
        Storage::disk('public')->assertExists($path);
        $this->assertSame(Storage::disk('public')->url($path), $response->json('avatar_url'));
        $this->getJson('/api/auth/me')->assertJsonPath('avatar_url', Storage::disk('public')->url($path));

        $this->deleteJson('/api/auth/avatar')->assertOk()->assertJsonPath('avatar_url', null);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_only_a_super_admin_can_change_the_organization_logo(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);
        $this->postJson('/api/organization/logo', ['logo' => UploadedFile::fake()->image('org.png', 300, 300)])->assertForbidden();

        $this->actingAsRole(Role::SuperAdmin);
        $this->postJson('/api/organization/logo', ['logo' => UploadedFile::fake()->image('org.png', 300, 300)])->assertOk();
        $path = $this->company->organization->fresh()->logo_path;
        Storage::disk('public')->assertExists($path);
        $this->getJson('/api/context')->assertJsonPath('organization.logo_url', Storage::disk('public')->url($path));

        $this->deleteJson('/api/organization/logo')->assertOk()->assertJsonPath('logo_url', null);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_a_super_admin_sets_the_tagline_shown_under_the_organization_name(): void
    {
        $this->actingAsRole(Role::SuperAdmin);
        $settings = ['name' => 'Global System', 'currency' => 'BDT', 'timezone' => 'Asia/Dhaka', 'date_format' => 'd M Y'];

        $this->putJson('/api/organization', [...$settings, 'tagline' => 'Mobile repair & accessories'])->assertOk();
        $this->getJson('/api/context')->assertJsonPath('organization.tagline', 'Mobile repair & accessories');

        $this->putJson('/api/organization', [...$settings, 'tagline' => str_repeat('x', 61)])->assertJsonValidationErrors('tagline');

        $this->putJson('/api/organization', [...$settings, 'tagline' => ''])->assertOk();
        $this->assertNull($this->company->organization->fresh()->tagline);
    }

    public function test_a_company_admin_can_set_the_picture_of_a_user_in_their_company(): void
    {
        $staff = User::factory()->role(Role::Staff)->create();
        $staff->branches()->attach($this->store->id);
        $this->actingAsRole(Role::CompanyAdmin);

        $this->postJson("/api/users/{$staff->id}/avatar", ['avatar' => UploadedFile::fake()->image('staff.jpg', 300, 300)])
            ->assertOk()
            ->assertJsonPath('avatar_url', Storage::disk('public')->url($staff->fresh()->avatar_path));

        $this->deleteJson("/api/users/{$staff->id}/avatar")->assertOk()->assertJsonPath('avatar_url', null);
    }

    public function test_pictures_of_users_outside_your_reach_cannot_be_changed(): void
    {
        $superAdmin = User::factory()->role(Role::SuperAdmin)->create();
        $outsider = User::factory()->role(Role::CompanyAdmin)->create();
        $outsider->companies()->attach(Company::factory()->create()->id);
        $this->actingAsRole(Role::CompanyAdmin);

        foreach ([$superAdmin, $outsider] as $user) {
            $this->postJson("/api/users/{$user->id}/avatar", ['avatar' => UploadedFile::fake()->image('x.jpg', 300, 300)])->assertNotFound();
        }

        $staff = $this->actingAsRole(Role::Staff, [$this->store]);
        $this->postJson("/api/users/{$staff->id}/avatar", ['avatar' => UploadedFile::fake()->image('x.jpg', 300, 300)])->assertForbidden();
    }

    public function test_profile_pictures_must_be_images(): void
    {
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->postJson('/api/auth/avatar', ['avatar' => UploadedFile::fake()->create('me.pdf', 10, 'application/pdf')])
            ->assertJsonValidationErrors('avatar');
    }
}
