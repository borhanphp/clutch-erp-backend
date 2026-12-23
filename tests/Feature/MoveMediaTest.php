<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MoveMediaTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_copies_every_stored_image_to_the_new_media_disk(): void
    {
        Storage::fake('public');
        Storage::fake('r2');
        config(['filesystems.media_disk' => 'r2']);

        $company = Company::factory()->create(['logo_path' => 'companies/1/logo.png']);
        $product = Product::factory()->for($company)->create();
        $photo = ProductImage::query()->create(['product_id' => $product->id, 'disk' => 'public', 'path' => 'products/1/1/a.jpg', 'sort_order' => 1]);
        ProductImage::query()->create(['product_id' => $product->id, 'disk' => 'public', 'path' => 'products/1/1/lost.jpg', 'sort_order' => 2]);
        Storage::disk('public')->put('companies/1/logo.png', 'logo');
        Storage::disk('public')->put('products/1/1/a.jpg', 'photo');

        $this->artisan('media:move')
            ->expectsOutputToContain('Copied 2 files from "public" to "r2"; 2 product photos now point at "r2".')
            ->expectsOutputToContain('products/1/1/lost.jpg')
            ->assertSuccessful();

        Storage::disk('r2')->assertExists(['companies/1/logo.png', 'products/1/1/a.jpg']);
        $this->assertSame('photo', Storage::disk('r2')->get('products/1/1/a.jpg'));
        $this->assertSame('r2', $photo->fresh()->disk);
        Storage::disk('public')->assertExists('products/1/1/a.jpg');
    }

    public function test_it_refuses_while_the_media_disk_is_still_the_old_one(): void
    {
        config(['filesystems.media_disk' => 'public']);

        $this->artisan('media:move')->assertFailed();
    }
}
