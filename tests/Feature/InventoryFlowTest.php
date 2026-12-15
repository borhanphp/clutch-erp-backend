<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class InventoryFlowTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
    }

    public function test_purchase_order_receipts_add_stock_and_reaverage_cost(): void
    {
        $product = $this->product();
        $supplier = Supplier::factory()->for($this->company)->create();
        $this->stockUp($this->warehouse, $product, 10, 10);

        $order = $this->tenantJson('POST', '/api/purchase-orders', [
            'branch_id' => $this->warehouse->id,
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'shipping' => 15,
            'items' => [['product_id' => $product->id, 'quantity' => 30, 'unit_cost' => 14, 'tax_rate' => 10]],
        ])->assertCreated()
            ->assertJsonPath('status', 'draft')
            ->assertJsonPath('subtotal', 420)
            ->assertJsonPath('tax_total', 42)
            ->assertJsonPath('total', 477)
            ->json();

        $this->tenantJson('POST', "/api/purchase-orders/{$order['id']}/order")->assertOk()->assertJsonPath('status', 'ordered');

        $itemId = $order['items'][0]['id'];

        $this->tenantJson('POST', "/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 10]],
        ])->assertOk()->assertJsonPath('status', 'partial');

        // (10 × 10 + 10 × 14) / 20 = 12
        $stock = BranchStock::query()->where('branch_id', $this->warehouse->id)->where('product_id', $product->id)->first();
        $this->assertEquals(20, $stock->quantity);
        $this->assertEquals(12, $stock->avg_cost);

        $this->tenantJson('POST', "/api/purchase-orders/{$order['id']}/receive", [
            'items' => [['id' => $itemId, 'quantity' => 25]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->tenantJson('POST', "/api/purchase-orders/{$order['id']}/receive", ['all' => true])
            ->assertOk()
            ->assertJsonPath('status', 'received')
            ->assertJsonCount(2, 'receipts');

        $this->assertEquals(40, $stock->fresh()->quantity);
    }

    public function test_sales_order_fulfilment_deducts_stock_and_captures_cost(): void
    {
        $product = $this->product(['sell_price' => 25]);
        $customer = Customer::factory()->for($this->company)->create();
        $this->stockUp($this->store, $product, 8, 11.5);

        $order = $this->tenantJson('POST', '/api/sales-orders', [
            'branch_id' => $this->store->id,
            'customer_id' => $customer->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_price' => 25, 'discount' => 5, 'tax_rate' => 10]],
        ])->assertCreated()
            ->assertJsonPath('subtotal', 125)
            ->assertJsonPath('discount_total', 5)
            ->assertJsonPath('total', 132)
            ->json();

        $this->tenantJson('POST', "/api/sales-orders/{$order['id']}/confirm")->assertOk()->assertJsonPath('status', 'confirmed');
        $this->tenantJson('POST', "/api/sales-orders/{$order['id']}/fulfil")
            ->assertOk()
            ->assertJsonPath('status', 'fulfilled')
            ->assertJsonPath('cost_total', 57.5)
            ->assertJsonPath('items.0.unit_cost', 11.5);

        $this->assertEquals(3, BranchStock::query()->where('branch_id', $this->store->id)->value('quantity'));
        $this->assertDatabaseHas('stock_movements', ['type' => 'sale', 'quantity' => -5, 'balance_after' => 3, 'reference_number' => $order['number']]);
    }

    public function test_sales_order_cannot_be_confirmed_without_stock(): void
    {
        $product = $this->product();
        $this->stockUp($this->store, $product, 2, 10);

        $order = $this->tenantJson('POST', '/api/sales-orders', [
            'branch_id' => $this->store->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'unit_price' => 20]],
        ])->assertCreated()->json();

        $this->tenantJson('POST', "/api/sales-orders/{$order['id']}/confirm")->assertUnprocessable()->assertJsonValidationErrors('items');
        $this->tenantJson('POST', "/api/sales-orders/{$order['id']}/fulfil")->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertEquals(2, BranchStock::query()->where('branch_id', $this->store->id)->value('quantity'));
        $this->assertSame(0, StockMovement::query()->where('type', 'sale')->count());
    }

    public function test_transfer_moves_stock_between_branches_at_source_cost(): void
    {
        $product = $this->product();
        $this->stockUp($this->warehouse, $product, 50, 8);

        $transfer = $this->tenantJson('POST', '/api/transfers', [
            'from_branch_id' => $this->warehouse->id,
            'to_branch_id' => $this->store->id,
            'transfer_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 20]],
        ])->assertCreated()->json();

        $this->tenantJson('POST', "/api/transfers/{$transfer['id']}/dispatch")->assertOk()->assertJsonPath('status', 'in_transit');
        $this->assertEquals(30, BranchStock::query()->where('branch_id', $this->warehouse->id)->value('quantity'));
        $this->assertEquals(0, (float) BranchStock::query()->where('branch_id', $this->store->id)->value('quantity'));

        $this->tenantJson('POST', "/api/transfers/{$transfer['id']}/receive")->assertOk()->assertJsonPath('status', 'received');

        $storeStock = BranchStock::query()->where('branch_id', $this->store->id)->first();
        $this->assertEquals(20, $storeStock->quantity);
        $this->assertEquals(8, $storeStock->avg_cost);
    }

    public function test_cancelling_an_in_transit_transfer_returns_stock_to_source(): void
    {
        $product = $this->product();
        $this->stockUp($this->warehouse, $product, 10, 5);

        $transfer = $this->tenantJson('POST', '/api/transfers', [
            'from_branch_id' => $this->warehouse->id,
            'to_branch_id' => $this->store->id,
            'transfer_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 4]],
        ])->json();

        $this->tenantJson('POST', "/api/transfers/{$transfer['id']}/dispatch")->assertOk();
        $this->tenantJson('POST', "/api/transfers/{$transfer['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');

        $this->assertEquals(10, BranchStock::query()->where('branch_id', $this->warehouse->id)->value('quantity'));
    }

    public function test_transfer_to_the_same_branch_is_rejected(): void
    {
        $product = $this->product();

        $this->tenantJson('POST', '/api/transfers', [
            'from_branch_id' => $this->warehouse->id,
            'to_branch_id' => $this->warehouse->id,
            'transfer_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('to_branch_id');
    }

    public function test_adjustment_posts_signed_movements_and_values_the_change(): void
    {
        $product = $this->product();
        $this->stockUp($this->warehouse, $product, 10, 6);

        $this->tenantJson('POST', '/api/adjustments', [
            'branch_id' => $this->warehouse->id,
            'reason' => 'damage',
            'adjustment_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => -3]],
        ])->assertCreated()
            ->assertJsonPath('value_change', -18)
            ->assertJsonPath('items.0.quantity', -3);

        $this->tenantJson('POST', '/api/adjustments', [
            'branch_id' => $this->warehouse->id,
            'reason' => 'loss',
            'adjustment_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity' => -50]],
        ])->assertUnprocessable();

        $this->assertEquals(7, BranchStock::query()->where('branch_id', $this->warehouse->id)->value('quantity'));
    }

    public function test_stock_and_dashboard_respect_the_selected_branch(): void
    {
        $product = $this->product(['reorder_level' => 10]);
        $this->stockUp($this->warehouse, $product, 40, 5);
        $this->stockUp($this->store, $product, 4, 5);

        $this->tenantJson('GET', '/api/stock')
            ->assertOk()
            ->assertJsonPath('data.0.on_hand', 44)
            ->assertJsonPath('summary.total_value', 220)
            ->assertJsonPath('summary.low_stock', 0);

        $this->tenantJson('GET', '/api/stock', branch: $this->store)
            ->assertOk()
            ->assertJsonPath('data.0.on_hand', 4)
            ->assertJsonPath('summary.low_stock', 1);

        $this->tenantJson('GET', '/api/dashboard', branch: $this->store)
            ->assertOk()
            ->assertJsonPath('kpis.stock_value', 20)
            ->assertJsonCount(30, 'trend')
            ->assertJsonCount(1, 'low_stock_items');
    }
}
