<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class StockReservationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Product $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
        $this->phone = $this->product();
        $this->stockUp($this->store, $this->phone, 5, 100);
    }

    public function test_confirming_an_order_holds_its_stock(): void
    {
        $order = $this->order(3);

        $this->tenantJson('POST', "/api/sales-orders/{$order}/confirm")->assertOk();

        $this->assertStock(onHand: 5, reserved: 3);
    }

    public function test_reserved_stock_cannot_be_promised_or_sold_twice(): void
    {
        $this->tenantJson('POST', "/api/sales-orders/{$this->order(4)}/confirm")->assertOk();
        $second = $this->order(2);

        $this->tenantJson('POST', "/api/sales-orders/{$second}/confirm")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items')
            ->assertJsonFragment(['items' => ["Insufficient stock for {$this->phone->name} ({$this->phone->sku}): 1 available, 2 required."]]);

        $this->tenantJson('POST', "/api/sales-orders/{$second}/fulfil")->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertStock(onHand: 5, reserved: 4);
    }

    public function test_shipping_a_confirmed_order_releases_its_hold_and_deducts_stock(): void
    {
        $order = $this->order(3);
        $this->tenantJson('POST', "/api/sales-orders/{$order}/confirm")->assertOk();

        $this->tenantJson('POST', "/api/sales-orders/{$order}/fulfil")->assertOk()->assertJsonPath('status', 'fulfilled');

        $this->assertStock(onHand: 2, reserved: 0);
    }

    public function test_cancelling_a_confirmed_order_gives_its_stock_back(): void
    {
        $order = $this->order(5);
        $this->tenantJson('POST', "/api/sales-orders/{$order}/confirm")->assertOk();

        $this->tenantJson('POST', "/api/sales-orders/{$order}/cancel")->assertOk();

        $this->assertStock(onHand: 5, reserved: 0);
        $this->tenantJson('POST', "/api/sales-orders/{$this->order(5)}/confirm")->assertOk();
    }

    public function test_cancelling_a_draft_does_not_touch_reservations(): void
    {
        $this->tenantJson('POST', "/api/sales-orders/{$this->order(2)}/confirm")->assertOk();

        $this->tenantJson('POST', "/api/sales-orders/{$this->order(1)}/cancel")->assertOk();

        $this->assertStock(onHand: 5, reserved: 2);
    }

    public function test_the_reorder_planner_treats_reserved_stock_as_spoken_for(): void
    {
        $this->phone->update(['reorder_level' => 3, 'reorder_quantity' => 10]);
        $this->tenantJson('POST', "/api/sales-orders/{$this->order(3)}/confirm")->assertOk();

        $line = collect($this->tenantJson('GET', '/api/reorder/plan?filter=all')->assertOk()->json('lines'))
            ->firstWhere('branch_id', $this->store->id);

        $this->assertEquals(5, $line['on_hand']);
        $this->assertEquals(3, $line['reserved']);
        $this->assertEquals(2, $line['position']);
        $this->assertTrue($line['needs_order']);
    }

    private function order(float $quantity): int
    {
        return $this->tenantJson('POST', '/api/sales-orders', [
            'branch_id' => $this->store->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->phone->id, 'quantity' => $quantity, 'unit_price' => 150]],
        ])->assertCreated()->json('id');
    }

    private function assertStock(float $onHand, float $reserved): void
    {
        $stock = BranchStock::query()->where('branch_id', $this->store->id)->where('product_id', $this->phone->id)->sole();

        $this->assertEquals($onHand, $stock->quantity);
        $this->assertEquals($reserved, $stock->reserved_quantity);
    }
}
