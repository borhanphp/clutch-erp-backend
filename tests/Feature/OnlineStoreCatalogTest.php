<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Company;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class OnlineStoreCatalogTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private OnlineStore $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->shop = OnlineStore::factory()->for($this->company)->create([
            'slug' => 'clutch-shop',
            'fulfilment_branch_id' => $this->store->id,
            'low_stock_threshold' => 5,
        ]);
    }

    public function test_the_shop_is_found_by_slug_or_custom_domain(): void
    {
        $this->shop->update(['domain' => 'shop.clutch.test']);

        $this->shopJson('/api/store/v1')->assertOk()->assertJsonPath('data.slug', 'clutch-shop')->assertJsonPath('data.payment_methods', ['cash_on_delivery']);
        $this->shopJson('/api/store/v1', 'SHOP.clutch.test')->assertOk()->assertJsonPath('data.name', $this->shop->name);
    }

    public function test_missing_unknown_or_disabled_shops_are_not_found(): void
    {
        $this->getJson('/api/store/v1/products')->assertNotFound();
        $this->shopJson('/api/store/v1/products', 'nope')->assertNotFound();

        $this->shop->update(['is_enabled' => false]);
        $this->shopJson('/api/store/v1/products')->assertNotFound();
    }

    public function test_only_active_published_products_of_this_company_in_published_categories_are_listed(): void
    {
        $hiddenCategory = Category::factory()->for($this->company)->create(['is_online' => false]);
        $visible = $this->onlineProduct(['name' => 'USB-C Cable']);
        $this->product(['name' => 'Not published']);
        $this->onlineProduct(['name' => 'Inactive', 'is_active' => false]);
        $this->onlineProduct(['name' => 'In hidden category', 'category_id' => $hiddenCategory->id]);
        Product::factory()->for(Company::factory())->create(['name' => 'Other company', 'is_online' => true]);

        $this->shopJson('/api/store/v1/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_products_show_tax_inclusive_prices_and_never_leak_internal_fields(): void
    {
        $supplier = Supplier::factory()->for($this->company)->create();
        $product = $this->onlineProduct([
            'cost_price' => 40,
            'sell_price' => 100,
            'tax_rate' => 15,
            'compare_at_price' => 140,
            'preferred_supplier_id' => $supplier->id,
        ]);
        $this->stockUp($this->store, $product, 30, 40);

        $card = $this->shopJson('/api/store/v1/products')->assertOk()->json('data.0');

        $this->assertEquals(115, $card['price']);
        $this->assertEquals(140, $card['compare_at_price']);
        $this->assertSame(18, $card['discount_percent']);
        $this->assertSame(['status' => 'in_stock', 'quantity_left' => null], $card['availability']);

        $json = json_encode($this->shopJson("/api/store/v1/products/{$product->slug}")->assertOk()->json());
        foreach (['cost_price', 'sell_price', 'avg_cost', 'preferred_supplier', 'reorder_level', 'available', '"quantity"', 'tax_rate'] as $secret) {
            $this->assertStringNotContainsString($secret, $json, "Leaked {$secret}");
        }
    }

    public function test_a_compare_price_at_or_below_the_selling_price_is_not_shown(): void
    {
        $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 0, 'compare_at_price' => 90]);

        $this->shopJson('/api/store/v1/products')->assertJsonPath('data.0.compare_at_price', null)->assertJsonPath('data.0.discount_percent', null);
    }

    public function test_stock_labels_use_the_dispatching_branch_and_subtract_reserved_stock(): void
    {
        $product = $this->onlineProduct();
        $this->stockUp($this->warehouse, $product, 100, 10);
        $this->stockUp($this->store, $product, 8, 10);

        $this->assertAvailability($product, 'in_stock', null);

        $this->reserve($product, 4);
        $this->assertAvailability($product, 'low_stock', 4);

        $this->reserve($product, 4);
        $this->assertAvailability($product, 'out_of_stock', 0);
    }

    public function test_made_to_order_products_are_always_in_stock(): void
    {
        $product = $this->onlineProduct(['allow_negative_stock' => true]);

        $this->assertAvailability($product, 'in_stock', null);
    }

    public function test_products_can_be_searched_filtered_and_sorted(): void
    {
        $cases = Category::factory()->for($this->company)->create(['name' => 'Phone Cases']);
        $cheap = $this->onlineProduct(['name' => 'Clear Case', 'sell_price' => 200, 'tax_rate' => 0, 'category_id' => $cases->id]);
        $dear = $this->onlineProduct(['name' => 'Leather Case', 'sell_price' => 900, 'tax_rate' => 0, 'category_id' => $cases->id]);
        $charger = $this->onlineProduct(['name' => 'Fast Charger', 'sell_price' => 500, 'tax_rate' => 0, 'is_featured' => true]);
        $this->stockUp($this->store, $cheap, 5, 1);
        $this->stockUp($this->store, $charger, 5, 1);

        $this->assertListed(['search' => 'case', 'sort' => 'price_asc'], [$cheap, $dear]);
        $this->assertListed(['category' => $cases->slug, 'sort' => 'price_desc'], [$dear, $cheap]);
        $this->assertListed(['in_stock' => 1, 'sort' => 'name'], [$cheap, $charger]);
        $this->assertListed(['min_price' => 300, 'max_price' => 600], [$charger]);
        $this->assertListed(['featured' => 1], [$charger]);
        $this->assertListed([], [$charger, $cheap, $dear], 'Featured first, then in stock, then by name.');
    }

    public function test_product_page_includes_photos_description_and_related_products(): void
    {
        $category = Category::factory()->for($this->company)->create();
        $product = $this->onlineProduct(['name' => 'Galaxy Screen Guard', 'category_id' => $category->id, 'description' => 'Internal note', 'online_description' => 'Tough tempered glass.']);
        $related = $this->onlineProduct(['category_id' => $category->id]);
        $product->images()->create(['disk' => 'public', 'path' => 'products/a.jpg', 'sort_order' => 1]);
        $product->images()->create(['disk' => 'public', 'path' => 'products/b.jpg', 'alt' => 'Front', 'sort_order' => 0]);

        $this->shopJson('/api/store/v1/products/galaxy-screen-guard')
            ->assertOk()
            ->assertJsonPath('data.description', 'Tough tempered glass.')
            ->assertJsonPath('data.category.slug', $category->slug)
            ->assertJsonCount(2, 'data.images')
            ->assertJsonPath('data.images.0.alt', 'Front')
            ->assertJsonPath('data.image.alt', 'Front')
            ->assertJsonPath('related.0.id', $related->id)
            ->assertJsonMissingPath('related.0.description');
    }

    public function test_unpublished_products_have_no_page(): void
    {
        $product = $this->product(['name' => 'Secret Prototype']);

        $this->shopJson("/api/store/v1/products/{$product->slug}")->assertNotFound();
    }

    public function test_categories_list_published_categories_with_product_counts(): void
    {
        $first = Category::factory()->for($this->company)->create(['name' => 'Chargers', 'sort_order' => 2]);
        $second = Category::factory()->for($this->company)->create(['name' => 'Cases', 'sort_order' => 1]);
        Category::factory()->for($this->company)->create(['is_online' => false]);
        $this->onlineProduct(['category_id' => $first->id]);
        $this->product(['category_id' => $first->id]);

        $this->shopJson('/api/store/v1/categories')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.product_count', 1);
    }

    public function test_categories_show_a_photo_from_a_published_product(): void
    {
        $category = Category::factory()->for($this->company)->create(['name' => 'Cases']);
        $empty = Category::factory()->for($this->company)->create(['name' => 'Cables']);
        $hidden = $this->product(['category_id' => $category->id]);
        $hidden->images()->create(['disk' => 'public', 'path' => 'products/hidden.jpg']);
        $plain = $this->onlineProduct(['category_id' => $category->id]);
        $plain->images()->create(['disk' => 'public', 'path' => 'products/plain.jpg']);
        $featured = $this->onlineProduct(['category_id' => $category->id, 'is_featured' => true]);
        $featured->images()->create(['disk' => 'public', 'path' => 'products/featured-2.jpg', 'sort_order' => 2]);
        $featured->images()->create(['disk' => 'public', 'path' => 'products/featured-1.jpg', 'sort_order' => 1]);
        $this->onlineProduct(['category_id' => $empty->id]);

        $categories = collect($this->shopJson('/api/store/v1/categories')->assertOk()->json('data'))->keyBy('slug');

        $this->assertStringEndsWith('products/featured-1.jpg', $categories[$category->slug]['image']['url']);
        $this->assertSame('Cases', $categories[$category->slug]['image']['alt']);
        $this->assertNull($categories[$empty->slug]['image']);
    }

    public function test_slugs_are_generated_uniquely_within_a_company(): void
    {
        $first = $this->product(['name' => 'Screen Guard']);
        $second = $this->product(['name' => 'Screen Guard']);
        $elsewhere = Product::factory()->for(Company::factory())->create(['name' => 'Screen Guard']);

        $this->assertSame('screen-guard', $first->slug);
        $this->assertSame('screen-guard-2', $second->slug);
        $this->assertSame('screen-guard', $elsewhere->slug);
    }

    private function onlineProduct(array $attributes = []): Product
    {
        return $this->product(['is_online' => true, ...$attributes]);
    }

    private function reserve(Product $product, float $quantity): void
    {
        app(InventoryService::class)->reserve($this->store->id, $product, $quantity);
    }

    private function shopJson(string $uri, string $store = 'clutch-shop'): TestResponse
    {
        return $this->getJson($uri, ['X-Store' => $store]);
    }

    private function assertAvailability(Product $product, string $status, ?int $left): void
    {
        $this->shopJson("/api/store/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.availability', ['status' => $status, 'quantity_left' => $left]);
    }

    /**
     * @param  list<Product>  $expected
     */
    private function assertListed(array $query, array $expected, string $message = ''): void
    {
        $ids = $this->shopJson('/api/store/v1/products?'.http_build_query($query))->assertOk()->json('data.*.id');

        $this->assertSame(array_map(fn (Product $product): int => $product->id, $expected), $ids, $message);
    }
}
