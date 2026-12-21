<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\OnlineStore;
use App\Models\Product;
use App\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class OnlineStoreCheckoutTest extends TestCase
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
            'delivery_charge_inside' => 60,
            'delivery_charge_outside' => 120,
            'free_delivery_over' => null,
        ]);
    }

    public function test_the_cart_is_priced_from_the_live_catalogue_with_delivery(): void
    {
        $cable = $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 15]);
        $case = $this->onlineProduct(['sell_price' => 250, 'tax_rate' => 0]);
        $this->stockUp($this->store, $cable, 10, 40);
        $this->stockUp($this->store, $case, 10, 90);

        $cart = $this->shopPost('/api/store/v1/cart', [
            'items' => [['product_id' => $cable->id, 'quantity' => 2], ['product_id' => $case->id, 'quantity' => 1]],
            'delivery_zone' => 'outside_dhaka',
        ])->assertOk()->json('data');

        $this->assertEquals(115, $cart['lines'][0]['unit_price']);
        $this->assertEquals(230, $cart['lines'][0]['line_total']);
        $this->assertEquals(480, $cart['subtotal']);
        $this->assertEquals(120, $cart['delivery_charge']);
        $this->assertEquals(600, $cart['total']);
        $this->assertFalse($cart['has_problems']);
        $this->assertArrayNotHasKey('cost_price', $cart['lines'][0]['product']);
    }

    public function test_the_cart_flags_sold_out_short_and_unpublished_products(): void
    {
        $soldOut = $this->onlineProduct();
        $short = $this->onlineProduct();
        $hidden = $this->product(['is_online' => false]);
        $this->stockUp($this->store, $short, 2, 10);
        $this->stockUp($this->store, $hidden, 5, 10);

        $cart = $this->shopPost('/api/store/v1/cart', [
            'items' => [
                ['product_id' => $soldOut->id, 'quantity' => 1],
                ['product_id' => $short->id, 'quantity' => 3],
                ['product_id' => $hidden->id, 'quantity' => 1],
            ],
        ])->assertOk()->json('data');

        $this->assertCount(2, $cart['lines']);
        $this->assertSame('out_of_stock', $cart['lines'][0]['problem']);
        $this->assertSame('not_enough_stock', $cart['lines'][1]['problem']);
        $this->assertSame(2, $cart['lines'][1]['max_quantity']);
        $this->assertTrue($cart['has_problems']);
        $this->assertNull($cart['delivery_charge']);
    }

    public function test_free_delivery_applies_over_the_threshold(): void
    {
        $this->shop->update(['free_delivery_over' => 500]);
        $phone = $this->onlineProduct(['sell_price' => 600, 'tax_rate' => 0]);
        $this->stockUp($this->store, $phone, 3, 300);

        $this->shopPost('/api/store/v1/cart', ['items' => [['product_id' => $phone->id, 'quantity' => 1]], 'delivery_zone' => 'inside_dhaka'])
            ->assertOk()
            ->assertJsonPath('data.delivery_charge', 0)
            ->assertJsonPath('data.total', 600);
    }

    public function test_placing_an_order_creates_a_confirmed_web_order_that_holds_stock(): void
    {
        $cable = $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 15]);
        $this->stockUp($this->store, $cable, 10, 40);

        $response = $this->placeOrder([['product_id' => $cable->id, 'quantity' => 2]])
            ->assertCreated()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.number', 'WEB-000001')
            ->assertJsonPath('data.total', 290)
            ->assertJsonPath('data.delivery_charge', 60)
            ->assertJsonPath('data.items.0.line_total', 230);

        $order = SalesOrder::query()->sole();
        $this->assertSame('online', $order->channel);
        $this->assertSame('confirmed', $order->status);
        $this->assertSame($this->store->id, $order->branch_id);
        $this->assertSame('01711223344', $order->shipping_phone);
        $this->assertSame($order->public_token, $response->json('token'));
        $this->assertEquals(2, BranchStock::query()->where('product_id', $cable->id)->value('reserved_quantity'));

        $customer = Customer::query()->sole();
        $this->assertSame('Rahim Uddin', $customer->name);
        $this->assertSame($customer->id, $order->customer_id);
    }

    public function test_repeat_shoppers_are_matched_by_mobile_number(): void
    {
        $existing = Customer::factory()->for($this->company)->create(['name' => 'Rahim (shop)', 'phone' => '01711223344', 'address' => 'Old address']);
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 10, 40);

        $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]], ['phone' => '+880 1711-223344'])->assertCreated();

        $this->assertSame(1, Customer::query()->count());
        $this->assertSame($existing->id, SalesOrder::query()->sole()->customer_id);
        $this->assertSame('Old address', $existing->refresh()->address);
    }

    public function test_an_order_cannot_take_more_than_is_in_stock(): void
    {
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 1, 40);

        $this->placeOrder([['product_id' => $cable->id, 'quantity' => 2]])
            ->assertUnprocessable()
            ->assertJsonPath('cart.lines.0.problem', 'not_enough_stock');

        $this->assertSame(0, SalesOrder::query()->count());
    }

    public function test_the_same_checkout_submitted_twice_places_one_order(): void
    {
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 10, 40);

        $first = $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]], ['checkout_key' => 'attempt-1'])->assertCreated();
        $second = $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]], ['checkout_key' => 'attempt-1'])->assertOk();

        $this->assertSame($first->json('data.number'), $second->json('data.number'));
        $this->assertSame(1, SalesOrder::query()->count());
    }

    public function test_checkout_validates_the_shoppers_details(): void
    {
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 10, 40);

        $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]], ['phone' => '123', 'name' => '', 'delivery_zone' => 'mars'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['phone', 'name', 'delivery_zone']);
    }

    public function test_shops_without_cash_on_delivery_take_no_orders(): void
    {
        $this->shop->update(['cash_on_delivery' => false]);
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 10, 40);

        $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]])->assertUnprocessable();
        $this->shopGet('/api/store/v1')->assertJsonPath('data.checkout', false);
    }

    public function test_shoppers_follow_their_order_by_its_secret_link_only(): void
    {
        $cable = $this->onlineProduct();
        $this->stockUp($this->store, $cable, 10, 40);
        $token = $this->placeOrder([['product_id' => $cable->id, 'quantity' => 1]])->json('token');

        $this->shopGet("/api/store/v1/orders/{$token}")
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.delivery.area', 'Mirpur')
            ->assertJsonMissingPath('data.items.0.unit_cost');

        $this->shopGet('/api/store/v1/orders/'.str_repeat('a', 40))->assertNotFound();

        $other = OnlineStore::factory()->create(['slug' => 'other-shop']);
        $this->shopGet("/api/store/v1/orders/{$token}", $other->slug)->assertNotFound();
    }

    public function test_staff_see_web_orders_with_delivery_details_and_fulfilling_ships_the_held_stock(): void
    {
        $cable = $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 0]);
        $this->stockUp($this->store, $cable, 10, 40);
        $this->placeOrder([['product_id' => $cable->id, 'quantity' => 3]])->assertCreated();
        $order = SalesOrder::query()->sole();

        $this->actingAsRole(Role::SuperAdmin);

        $this->tenantJson('GET', '/api/sales-orders?channel=online')->assertOk()->assertJsonPath('data.0.number', 'WEB-000001');
        $this->tenantJson('GET', "/api/sales-orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('shipping_address', 'House 12, Road 3')
            ->assertJsonPath('delivery_charge', 60)
            ->assertJsonMissingPath('public_token');

        $this->tenantJson('POST', "/api/sales-orders/{$order->id}/fulfil")->assertOk()->assertJsonPath('status', 'fulfilled');

        $stock = BranchStock::query()->where('product_id', $cable->id)->sole();
        $this->assertEquals(7, $stock->quantity);
        $this->assertEquals(0, $stock->reserved_quantity);
    }

    public function test_the_catalogue_can_list_products_on_sale(): void
    {
        $deal = $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 0, 'compare_at_price' => 150]);
        $this->onlineProduct(['sell_price' => 100, 'tax_rate' => 0, 'compare_at_price' => null]);

        $this->shopGet('/api/store/v1/products?on_sale=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $deal->id);
    }

    private function onlineProduct(array $attributes = []): Product
    {
        return $this->product(['is_online' => true, 'allow_negative_stock' => false, ...$attributes]);
    }

    /**
     * @param  list<array{product_id: int, quantity: int}>  $items
     * @param  array<string, mixed>  $overrides
     */
    private function placeOrder(array $items, array $overrides = []): TestResponse
    {
        return $this->shopPost('/api/store/v1/orders', [
            'items' => $items,
            'name' => 'Rahim Uddin',
            'phone' => '01711-223344',
            'address' => 'House 12, Road 3',
            'area' => 'Mirpur',
            'delivery_zone' => 'inside_dhaka',
            'payment_method' => 'cash_on_delivery',
            ...$overrides,
        ]);
    }

    private function shopPost(string $uri, array $data): TestResponse
    {
        return $this->postJson($uri, $data, ['X-Store' => 'clutch-shop']);
    }

    private function shopGet(string $uri, string $store = 'clutch-shop'): TestResponse
    {
        return $this->getJson($uri, ['X-Store' => $store]);
    }
}
