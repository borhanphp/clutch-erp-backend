<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class PosSaleTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Product $charger;

    private Product $cable;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->charger = $this->product(['name' => 'Charger', 'sell_price' => 100, 'tax_rate' => 0]);
        $this->cable = $this->product(['name' => 'Cable', 'sell_price' => 50, 'tax_rate' => 0]);
        $this->stockUp($this->store, $this->charger, 10, 60);
        $this->stockUp($this->store, $this->cable, 5, 30);
    }

    /**
     * @return array<string, mixed>
     */
    private function sale(array $overrides = []): array
    {
        return [
            'branch_id' => $this->store->id,
            'items' => [
                ['product_id' => $this->charger->id, 'quantity' => 2, 'unit_price' => 100],
                ['product_id' => $this->cable->id, 'quantity' => 1, 'unit_price' => 50],
            ],
            'payments' => [['method' => 'cash', 'amount' => 250]],
            ...$overrides,
        ];
    }

    public function test_a_sale_at_the_till_takes_stock_and_split_payments_in_one_step(): void
    {
        $this->tenantJson('POST', '/api/pos/sales', $this->sale([
            'discount' => 25,
            'payments' => [
                ['method' => 'cash', 'amount' => 200],
                ['method' => 'card', 'amount' => 25, 'reference' => 'VISA 4242'],
            ],
        ]))
            ->assertCreated()
            ->assertJsonPath('number', 'POS-000001')
            ->assertJsonPath('channel', 'pos')
            ->assertJsonPath('status', 'fulfilled')
            ->assertJsonPath('discount_total', 25)
            ->assertJsonPath('total', 225)
            ->assertJsonPath('paid_total', 225)
            ->assertJsonPath('cost_total', 150)
            ->assertJsonPath('payments.1.method', 'card')
            ->assertJsonPath('payments.1.reference', 'VISA 4242')
            // The bill discount is shared by value: 200 of charger, 50 of cable.
            ->assertJsonPath('items.0.discount', 20)
            ->assertJsonPath('items.1.discount', 5);

        $this->assertSame(8.0, $this->onHand($this->charger));
        $this->assertSame(4.0, $this->onHand($this->cable));

        // Back-office sales orders keep their own number series.
        $this->actingAsRole(Role::CompanyAdmin);
        $this->tenantJson('POST', '/api/sales-orders', [
            'branch_id' => $this->store->id,
            'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->cable->id, 'quantity' => 1, 'unit_price' => 50]],
        ])->assertCreated()->assertJsonPath('number', 'SO-000001')->assertJsonPath('channel', 'order');
    }

    public function test_walk_in_sales_must_be_paid_in_full(): void
    {
        $this->tenantJson('POST', '/api/pos/sales', $this->sale(['payments' => [['method' => 'cash', 'amount' => 100]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('customer_id');

        $this->assertSame(10.0, $this->onHand($this->charger));
        $this->assertSame(0, SalesOrder::query()->count());
        $this->assertSame(0, Payment::query()->count());
    }

    public function test_a_known_customer_can_leave_a_balance_due(): void
    {
        $customer = Customer::factory()->for($this->company)->create();

        $this->tenantJson('POST', '/api/pos/sales', $this->sale([
            'customer_id' => $customer->id,
            'payments' => [['method' => 'mobile_banking', 'amount' => 100, 'reference' => 'TX1']],
        ]))->assertCreated()->assertJsonPath('total', 250)->assertJsonPath('paid_total', 100);
    }

    public function test_the_till_finds_a_customer_by_mobile_number(): void
    {
        $customer = Customer::factory()->for($this->company)->create(['name' => 'Karim', 'phone' => '01811223344']);
        Customer::factory()->for($this->company)->create(['phone' => '01900000000']);

        $this->tenantJson('GET', '/api/customers?search=01811')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $customer->id);
    }

    public function test_payments_cannot_exceed_the_total(): void
    {
        $this->tenantJson('POST', '/api/pos/sales', $this->sale(['payments' => [['method' => 'cash', 'amount' => 300]]]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payments');
    }

    public function test_a_sale_is_refused_when_the_branch_is_short_of_stock(): void
    {
        $this->tenantJson('POST', '/api/pos/sales', $this->sale([
            'items' => [['product_id' => $this->cable->id, 'quantity' => 6, 'unit_price' => 50]],
            'payments' => [['method' => 'cash', 'amount' => 300]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertSame(5.0, $this->onHand($this->cable));
        $this->assertSame(0, Payment::query()->count());
    }

    private function onHand(Product $product): float
    {
        return (float) BranchStock::query()->where('branch_id', $this->store->id)->where('product_id', $product->id)->value('quantity');
    }
}
