<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class AutoReorderTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
        $this->supplier = Supplier::factory()->for($this->company)->create(['lead_time_days' => 5]);
    }

    public function test_selling_down_to_the_reorder_level_raises_an_automatic_draft_purchase_order(): void
    {
        $product = $this->autoProduct(['reorder_level' => 10, 'reorder_quantity' => 25, 'cost_price' => 4, 'tax_rate' => 10]);
        $this->stockUp($this->store, $product, 15, 4);

        $this->sell($product, 4);
        $this->assertSame(0, PurchaseOrder::query()->count(), 'Still above the reorder level.');

        $this->sell($product, 1);

        $order = PurchaseOrder::query()->with('items')->sole();
        $this->assertSame('draft', $order->status);
        $this->assertSame('auto', $order->source);
        $this->assertNull($order->created_by);
        $this->assertSame($this->store->id, $order->branch_id);
        $this->assertSame($this->supplier->id, $order->supplier_id);
        $this->assertSame(now()->addDays(5)->toDateString(), $order->expected_date->toDateString());
        $this->assertCount(1, $order->items);
        $this->assertEquals(25, $order->items[0]->quantity);
        $this->assertEquals(4, $order->items[0]->unit_cost);
        $this->assertEquals(10, $order->items[0]->tax_rate);
        $this->assertStringContainsString('Auto-reorder', $order->notes);
    }

    public function test_stock_already_on_order_is_not_ordered_again(): void
    {
        $product = $this->autoProduct(['reorder_level' => 10, 'reorder_quantity' => 25]);
        $this->stockUp($this->store, $product, 11, 4);

        $this->sell($product, 2); // 9 on hand → order 25
        $this->sell($product, 1); // 8 on hand + 25 on order = 33, well above 10

        $order = PurchaseOrder::query()->with('items')->sole();
        $this->assertEquals(25, $order->items->sole()->quantity);
    }

    public function test_new_shortfalls_for_the_same_supplier_are_merged_into_the_open_automatic_draft(): void
    {
        $cable = $this->autoProduct(['reorder_level' => 5, 'reorder_quantity' => 20, 'cost_price' => 2]);
        $screen = $this->autoProduct(['reorder_level' => 3, 'reorder_quantity' => 6, 'cost_price' => 30]);
        $this->stockUp($this->store, $cable, 6, 2);
        $this->stockUp($this->store, $screen, 4, 30);

        $this->sell($cable, 2);
        $this->sell($screen, 2);

        $order = PurchaseOrder::query()->with('items')->sole();
        $this->assertEqualsCanonicalizing([$cable->id, $screen->id], $order->items->pluck('product_id')->all());
        $this->assertEquals(20 * 2 + 6 * 30, $order->subtotal);
    }

    public function test_products_without_auto_reorder_are_left_alone(): void
    {
        $product = $this->product(['reorder_level' => 10, 'reorder_quantity' => 25, 'preferred_supplier_id' => $this->supplier->id]);
        $this->stockUp($this->store, $product, 12, 4);

        $this->sell($product, 10);

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_company_switch_turns_auto_reorder_off(): void
    {
        $this->company->update(['auto_reorder_enabled' => false]);
        $product = $this->autoProduct(['reorder_level' => 10, 'reorder_quantity' => 25]);
        $this->stockUp($this->store, $product, 12, 4);

        $this->sell($product, 10);

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_automatic_orders_can_be_sent_to_the_supplier_straight_away(): void
    {
        $this->company->update(['auto_po_status' => 'ordered']);
        $product = $this->autoProduct(['reorder_level' => 10, 'reorder_quantity' => 25]);
        $this->stockUp($this->store, $product, 12, 4);

        $this->sell($product, 5);

        $order = PurchaseOrder::query()->sole();
        $this->assertSame('ordered', $order->status);
        $this->assertNotNull($order->ordered_at);
    }

    public function test_forecast_sets_the_reorder_point_from_demand_and_lead_time(): void
    {
        // No manual reorder level: the limit comes entirely from the forecast.
        $product = $this->product(['reorder_level' => 0, 'reorder_quantity' => 0, 'preferred_supplier_id' => $this->supplier->id]);
        $this->stockUp($this->store, $product, 0.0 + 500, 4);
        $this->sellDailyFor($product, days: 42, perDay: 4);

        $line = collect($this->tenantJson('GET', '/api/reorder/plan', [], $this->store)->assertOk()->json('lines'))->firstWhere('product_id', $product->id);

        $this->assertNotSame('insufficient_data', $line['method']);
        $this->assertEqualsWithDelta(4, $line['daily_demand'], 0.01);
        $this->assertEquals(5, $line['lead_time_days']);
        $this->assertSame('supplier', $line['lead_time_source']);
        // Steady demand: lead-time demand 4 × 5 = 20, with almost no forecast error to buffer.
        $this->assertEqualsWithDelta(20, $line['reorder_point'], 0.5);
        $this->assertSame('forecast', $line['reorder_point_basis']);
        $this->assertFalse($line['needs_order']);
        $this->assertEquals(100, $line['accuracy']);

        // Sell the store down to 19: the forecast reorder point is hit and auto-reorder orders up to
        // reorder point + 14 cover days of demand (20 + 56 = 76) → 76 − 19 = 57.
        $product->update(['auto_reorder' => true]);
        $this->sell($product, 500 - 42 * 4 - 19);

        $order = PurchaseOrder::query()->with('items')->sole();
        $this->assertEqualsWithDelta(57, $order->items->sole()->quantity, 1);
    }

    public function test_reorder_plan_flags_items_that_will_run_out_before_delivery(): void
    {
        $product = $this->product(['reorder_level' => 0, 'preferred_supplier_id' => $this->supplier->id]);
        $this->stockUp($this->store, $product, 300, 4);
        $this->sellDailyFor($product, days: 30, perDay: 6);
        $this->sell($product, 300 - 30 * 6 - 12); // 12 left: two days of cover, five days lead time

        $this->tenantJson('GET', '/api/reorder/plan', [], $this->store)
            ->assertOk()
            ->assertJsonPath('lines.0.product_id', $product->id)
            ->assertJsonPath('lines.0.status', 'urgent')
            ->assertJsonPath('lines.0.needs_order', true)
            ->assertJsonPath('summary.urgent', 1);
    }

    public function test_product_forecast_returns_history_projection_and_model_scores(): void
    {
        $product = $this->product(['preferred_supplier_id' => $this->supplier->id]);
        $this->stockUp($this->store, $product, 400, 4);
        $this->sellDailyFor($product, days: 30, perDay: 3);

        $branch = $this->tenantJson('GET', "/api/reorder/products/{$product->id}", [], $this->store)
            ->assertOk()
            ->assertJsonCount(1)
            ->json('0');

        $this->assertCount(30, $branch['future']);
        $this->assertNotEmpty($branch['past']);
        $this->assertArrayHasKey('exponential_smoothing', $branch['model']['candidates']);
        $this->assertEqualsWithDelta(3, $branch['future'][0]['forecast'], 0.01);
    }

    public function test_planner_selection_creates_one_draft_per_branch_and_supplier(): void
    {
        $other = Supplier::factory()->for($this->company)->create();
        $a = $this->product();
        $b = $this->product();

        $this->tenantJson('POST', '/api/reorder/purchase-orders', [
            'lines' => [
                ['branch_id' => $this->store->id, 'product_id' => $a->id, 'supplier_id' => $this->supplier->id, 'quantity' => 5],
                ['branch_id' => $this->store->id, 'product_id' => $b->id, 'supplier_id' => $this->supplier->id, 'quantity' => 3],
                ['branch_id' => $this->warehouse->id, 'product_id' => $a->id, 'supplier_id' => $other->id, 'quantity' => 40],
            ],
        ])->assertCreated()->assertJsonCount(2, 'orders');

        $this->assertSame(2, PurchaseOrder::query()->where('source', 'planner')->where('status', 'draft')->count());
    }

    public function test_staff_can_view_the_plan_but_not_raise_orders_or_change_settings(): void
    {
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->tenantJson('GET', '/api/reorder/plan', [], $this->store)->assertOk();
        $this->tenantJson('POST', '/api/reorder/run', [], $this->store)->assertForbidden();
        $this->tenantJson('PUT', '/api/reorder/settings', [
            'auto_reorder_enabled' => false, 'reorder_service_level' => 90, 'reorder_cover_days' => 7, 'auto_po_status' => 'draft',
        ], $this->store)->assertForbidden();
    }

    public function test_bulk_switch_enables_auto_reorder_and_sets_the_supplier(): void
    {
        $products = collect([$this->product(), $this->product()]);

        $this->tenantJson('POST', '/api/reorder/auto-reorder', [
            'product_ids' => $products->pluck('id')->all(),
            'enabled' => true,
            'preferred_supplier_id' => $this->supplier->id,
        ])->assertOk()->assertJsonPath('missing_supplier', 0);

        $products->each(function (Product $product): void {
            $product->refresh();
            $this->assertTrue($product->auto_reorder);
            $this->assertSame($this->supplier->id, $product->preferred_supplier_id);
        });
    }

    public function test_scheduled_command_sweeps_every_company(): void
    {
        $product = $this->product(['reorder_level' => 10, 'reorder_quantity' => 25, 'preferred_supplier_id' => $this->supplier->id]);
        $this->stockUp($this->store, $product, 5, 4);
        $product->update(['auto_reorder' => true]); // switched on after stock was already low

        $this->artisan('inventory:auto-reorder')->assertSuccessful();

        $this->assertSame(1, PurchaseOrder::query()->where('source', 'auto')->count());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function autoProduct(array $attributes = []): Product
    {
        return $this->product([...$attributes, 'auto_reorder' => true, 'preferred_supplier_id' => $this->supplier->id]);
    }

    private function sell(Product $product, float $quantity): void
    {
        app(InventoryService::class)->post($this->store->id, $product->fresh(), 'sale', -$quantity);
    }

    /**
     * Record the same sale every day for the past $days days, ending yesterday.
     */
    private function sellDailyFor(Product $product, int $days, float $perDay): void
    {
        for ($offset = $days; $offset >= 1; $offset--) {
            $this->travelTo(now()->startOfDay()->subDays($offset)->setTime(12, 0));
            $this->sell($product, $perDay);
            $this->travelBack();
        }
    }
}
