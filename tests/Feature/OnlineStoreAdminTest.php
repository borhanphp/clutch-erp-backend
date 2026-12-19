<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Company;
use App\Models\OnlineStore;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class OnlineStoreAdminTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        Storage::fake('public');
    }

    public function test_each_company_gets_a_disabled_shop_with_defaults_the_first_time_settings_are_opened(): void
    {
        $this->company->update(['name' => 'Clutch Mobile', 'phone' => '+880 1700 000000']);
        $this->actingAsRole(Role::CompanyAdmin);

        $this->tenantJson('GET', '/api/online-store')
            ->assertOk()
            ->assertJsonPath('is_enabled', false)
            ->assertJsonPath('slug', 'clutch-mobile')
            ->assertJsonPath('contact_phone', '+880 1700 000000')
            ->assertJsonPath('fulfilment_branch_id', $this->warehouse->id)
            ->assertJsonPath('stats.published_products', 0);

        $this->assertSame(1, OnlineStore::query()->count());
    }

    public function test_company_admins_can_open_the_shop(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);

        $this->tenantJson('PUT', '/api/online-store', $this->settings(['domain' => 'Shop.Clutch.test']))
            ->assertOk()
            ->assertJsonPath('is_enabled', true)
            ->assertJsonPath('domain', 'shop.clutch.test')
            ->assertJsonPath('fulfilment_branch_id', $this->store->id);
    }

    public function test_an_open_shop_needs_a_dispatching_branch_of_its_own_company(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);
        $foreignBranch = Company::factory()->create()->branches()->create(['name' => 'Elsewhere', 'code' => 'EL', 'type' => 'store']);

        $this->tenantJson('PUT', '/api/online-store', $this->settings(['fulfilment_branch_id' => null]))->assertJsonValidationErrors('fulfilment_branch_id');
        $this->tenantJson('PUT', '/api/online-store', $this->settings(['fulfilment_branch_id' => $foreignBranch->id]))->assertJsonValidationErrors('fulfilment_branch_id');
    }

    public function test_shop_addresses_must_be_unique_and_well_formed(): void
    {
        OnlineStore::factory()->create(['slug' => 'taken', 'domain' => 'taken.test']);
        $this->actingAsRole(Role::CompanyAdmin);

        $this->tenantJson('PUT', '/api/online-store', $this->settings(['slug' => 'taken']))->assertJsonValidationErrors('slug');
        $this->tenantJson('PUT', '/api/online-store', $this->settings(['slug' => 'Bad Slug!']))->assertJsonValidationErrors('slug');
        $this->tenantJson('PUT', '/api/online-store', $this->settings(['domain' => 'taken.test']))->assertJsonValidationErrors('domain');
        $this->tenantJson('PUT', '/api/online-store', $this->settings(['domain' => 'https://shop.test/']))->assertJsonValidationErrors('domain');
    }

    public function test_managers_and_staff_cannot_change_shop_settings(): void
    {
        $this->actingAsRole(Role::BranchManager, [$this->store]);

        $this->tenantJson('GET', '/api/online-store')->assertOk();
        $this->tenantJson('PUT', '/api/online-store', $this->settings())->assertForbidden();
    }

    public function test_products_can_be_published_with_shop_fields(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);
        $product = $this->product(['name' => 'Fast Charger']);

        $this->tenantJson('PUT', "/api/products/{$product->id}", [
            ...$product->only(['name', 'sku', 'cost_price', 'sell_price']),
            'is_online' => true,
            'is_featured' => true,
            'compare_at_price' => 999,
            'online_description' => 'Charges in 30 minutes.',
            'slug' => '',
        ])->assertOk();

        $product->refresh();
        $this->assertTrue($product->is_online);
        $this->assertTrue($product->is_featured);
        $this->assertSame('fast-charger', $product->slug, 'A blank slug is regenerated from the name.');

        $this->tenantJson('GET', '/api/products?online=1')->assertJsonPath('total', 1);
    }

    public function test_photos_can_be_uploaded_reordered_and_removed(): void
    {
        $this->actingAsRole(Role::BranchManager, [$this->store]);
        $product = $this->product();

        $first = $this->upload($product)->assertCreated()->json();
        $second = $this->upload($product, 'Back view')->assertCreated()->assertJsonPath('alt', 'Back view')->json();

        Storage::disk('public')->assertExists($product->images()->find($first['id'])->path);
        $this->assertStringContainsString("/storage/products/{$this->company->id}/{$product->id}/", $first['url']);
        $this->assertArrayNotHasKey('path', $first);

        $this->tenantJson('PUT', "/api/products/{$product->id}/images/order", ['ids' => [$second['id'], $first['id']]])
            ->assertOk()
            ->assertJsonPath('0.id', $second['id']);

        $path = $product->images()->find($first['id'])->path;
        $this->tenantJson('DELETE', "/api/products/{$product->id}/images/{$first['id']}")->assertOk();
        Storage::disk('public')->assertMissing($path);
        $this->assertSame(1, $product->images()->count());
    }

    public function test_photo_uploads_are_validated_and_capped(): void
    {
        $this->actingAsRole(Role::CompanyAdmin);
        $product = $this->product();

        $this->tenantJson('POST', "/api/products/{$product->id}/images", ['image' => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])
            ->assertJsonValidationErrors('image');

        foreach (range(1, 8) as $ignored) {
            $product->images()->create(['disk' => 'public', 'path' => 'x.jpg']);
        }

        $this->upload($product)->assertJsonValidationErrors('image');
    }

    public function test_staff_cannot_manage_photos_and_other_companies_photos_are_out_of_reach(): void
    {
        $other = Product::factory()->for(Company::factory())->create();

        $this->actingAsRole(Role::Staff, [$this->store]);
        $this->upload($this->product())->assertForbidden();

        $this->actingAsRole(Role::CompanyAdmin);
        $this->upload($other)->assertNotFound();
    }

    private function upload(Product $product, ?string $alt = null)
    {
        return $this->tenantJson('POST', "/api/products/{$product->id}/images", [
            'image' => UploadedFile::fake()->image('photo.jpg', 800, 800),
            'alt' => $alt,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(array $overrides = []): array
    {
        return [
            'is_enabled' => true,
            'name' => 'Clutch Shop',
            'slug' => 'clutch-shop',
            'domain' => null,
            'tagline' => 'Phones, parts and repairs',
            'fulfilment_branch_id' => $this->store->id,
            'contact_phone' => '+880 1700 000000',
            'contact_email' => 'shop@clutch.test',
            'address' => 'Dhaka',
            'delivery_charge_inside' => 60,
            'delivery_charge_outside' => 120,
            'free_delivery_over' => 5000,
            'cash_on_delivery' => true,
            'low_stock_threshold' => 5,
            ...$overrides,
        ];
    }
}
