<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Customer;
use App\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class ServiceJobTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
    }

    /**
     * @return array<string, mixed>
     */
    private function intake(array $overrides = []): array
    {
        return [
            'branch_id' => $this->store->id,
            'received_date' => now()->toDateString(),
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01711000000',
            'device_brand' => 'Samsung',
            'device_model' => 'Galaxy A54',
            'imei_1' => '356789104512345',
            'imei_2' => '356789104512352',
            'accessories' => ['phone', 'sim', 'charger'],
            'problem' => 'Screen cracked, touch not working',
            'condition_notes' => 'Back panel scratched',
            'estimated_delivery_date' => now()->addDays(2)->toDateString(),
            'estimated_cost' => 3500,
            'advance_paid' => 1000,
            ...$overrides,
        ];
    }

    public function test_a_received_device_is_repaired_with_stock_parts_and_delivered(): void
    {
        $screen = $this->product(['name' => 'A54 Display', 'sell_price' => 2800]);
        $this->stockUp($this->store, $screen, 3, 2000);

        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake())
            ->assertCreated()
            ->assertJsonPath('number', 'JOB-000001')
            ->assertJsonPath('status', 'received')
            ->assertJsonPath('accessories', ['phone', 'sim', 'charger'])
            ->assertJsonPath('imei_1', '356789104512345')
            ->assertJsonPath('company.name', $this->company->name)
            ->assertJsonPath('balance_due', 2500) // estimate 3500 less 1000 advance until the bill is set
            ->json();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/start")->assertOk()->assertJsonPath('status', 'in_progress');

        $this->tenantJson('PUT', "/api/service-jobs/{$job['id']}", $this->intake([
            'work_done' => 'Replaced display assembly',
            'service_charge' => 700,
            'warranty_days' => 30,
            'items' => [['product_id' => $screen->id, 'quantity' => 1, 'unit_price' => 2800]],
        ]))->assertOk()
            ->assertJsonPath('parts_total', 2800)
            ->assertJsonPath('total', 3500)
            ->assertJsonPath('balance_due', 2500);

        // Nothing leaves stock until the repair is complete.
        $stock = BranchStock::query()->where('branch_id', $this->store->id)->where('product_id', $screen->id)->first();
        $this->assertEquals(3, $stock->quantity);

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")
            ->assertOk()
            ->assertJsonPath('status', 'ready')
            ->assertJsonPath('cost_total', 2000);

        $this->assertEquals(2, $stock->fresh()->quantity);
        $this->assertDatabaseHas('stock_movements', [
            'product_id' => $screen->id,
            'type' => 'service',
            'quantity' => -1,
            'reference_number' => 'JOB-000001',
        ]);

        // Locked once the parts are consumed.
        $this->tenantJson('PUT', "/api/service-jobs/{$job['id']}", $this->intake())->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 2300, 'discount' => 200])
            ->assertOk()
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('total', 3300)
            ->assertJsonPath('paid_on_delivery', 2300)
            ->assertJsonPath('balance_due', 0);
    }

    public function test_jobs_are_linked_to_one_customer_per_phone_number(): void
    {
        $first = $this->tenantJson('POST', '/api/service-jobs', $this->intake())->assertCreated()->json();
        $second = $this->tenantJson('POST', '/api/service-jobs', $this->intake(['device_brand' => 'Xiaomi']))->assertCreated()->json();

        $this->assertNotNull($first['customer_id']);
        $this->assertSame($first['customer_id'], $second['customer_id']);
        $this->assertSame(1, Customer::query()->where('phone', '01711000000')->count());
        $this->assertSame('JOB-000002', $second['number']);
    }

    public function test_completion_is_blocked_when_parts_are_out_of_stock(): void
    {
        $battery = $this->product(['allow_negative_stock' => false]);

        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake([
            'items' => [['product_id' => $battery->id, 'quantity' => 1, 'unit_price' => 900]],
        ]))->assertCreated()->json();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertUnprocessable()->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('service_jobs', ['id' => $job['id'], 'status' => 'received']);
        $this->assertSame(0, StockMovement::query()->where('type', 'service')->count());
    }

    public function test_delivery_payment_cannot_exceed_the_balance(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake(['service_charge' => 1500, 'advance_paid' => 500]))->json();
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertOk();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 1200])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment');
    }

    public function test_a_job_finished_with_nothing_billed_is_charged_its_estimate(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake(['estimated_cost' => 5000, 'advance_paid' => 1000]))->json();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")
            ->assertOk()
            ->assertJsonPath('service_charge', 5000)
            ->assertJsonPath('total', 5000)
            ->assertJsonPath('balance_due', 4000);

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 4000])
            ->assertOk()
            ->assertJsonPath('balance_due', 0);
    }

    public function test_a_billed_job_keeps_its_bill_when_finished(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake(['estimated_cost' => 5000, 'service_charge' => 4200]))->json();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")
            ->assertOk()
            ->assertJsonPath('total', 4200)
            ->assertJsonPath('balance_due', 3200);
    }

    public function test_only_open_jobs_can_be_cancelled(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake())->json();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/cancel")
            ->assertOk()
            ->assertJsonPath('status', 'cancelled')
            ->assertJsonPath('balance_due', 0);

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertUnprocessable();
    }

    public function test_jobs_can_be_found_by_imei_or_phone(): void
    {
        $this->tenantJson('POST', '/api/service-jobs', $this->intake())->assertCreated();
        $this->tenantJson('POST', '/api/service-jobs', $this->intake(['customer_phone' => '01822000000', 'imei_1' => '111111111111111', 'imei_2' => null]))->assertCreated();

        $this->tenantJson('GET', '/api/service-jobs?search=104512352')->assertOk()->assertJsonCount(1, 'data');
        $this->tenantJson('GET', '/api/service-jobs?search=01822')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.imei_1', '111111111111111')
            ->assertJsonPath('counts.received', 2);
    }

    public function test_the_service_report_totals_delivered_work_parts_and_unpaid_balances(): void
    {
        $battery = $this->product(['name' => 'iPhone 11 Battery']);
        $this->stockUp($this->store, $battery, 5, 1200);

        $paid = $this->tenantJson('POST', '/api/service-jobs', $this->intake([
            'service_charge' => 500,
            'advance_paid' => 1000,
            'items' => [['product_id' => $battery->id, 'quantity' => 1, 'unit_price' => 2000]],
        ]))->json();
        $this->tenantJson('POST', "/api/service-jobs/{$paid['id']}/complete")->assertOk();
        $this->tenantJson('POST', "/api/service-jobs/{$paid['id']}/deliver", ['payment' => 1500])->assertOk();

        $owing = $this->tenantJson('POST', '/api/service-jobs', $this->intake([
            'customer_phone' => '01822000000',
            'device_brand' => 'Xiaomi',
            'service_charge' => 800,
            'advance_paid' => 0,
        ]))->json();
        $this->tenantJson('POST', "/api/service-jobs/{$owing['id']}/complete")->assertOk();
        $this->tenantJson('POST', "/api/service-jobs/{$owing['id']}/deliver", ['payment' => 300])->assertOk();

        $open = $this->tenantJson('POST', '/api/service-jobs', $this->intake())->json();
        $this->tenantJson('POST', "/api/service-jobs/{$open['id']}/start")->assertOk();

        $this->tenantJson('GET', '/api/reports/service-jobs')
            ->assertOk()
            ->assertJsonPath('totals.received', 3)
            ->assertJsonPath('totals.delivered', 2)
            ->assertJsonPath('totals.revenue', 3300)
            ->assertJsonPath('totals.service_charges', 1300)
            ->assertJsonPath('totals.parts_revenue', 2000)
            ->assertJsonPath('totals.parts_cost', 1200)
            ->assertJsonPath('totals.profit', 2100)
            ->assertJsonPath('totals.collected', 3800) // 1000 + 1000 advances, 1500 + 300 on delivery
            ->assertJsonPath('open.in_progress', 1)
            ->assertJsonPath('open.unpaid_balances', 500)
            ->assertJsonPath('parts_used.0.name', 'iPhone 11 Battery')
            ->assertJsonPath('parts_used.0.quantity', 1)
            ->assertJsonPath('by_brand.0.brand', 'Samsung')
            ->assertJsonPath('by_brand.0.jobs', 2)
            ->assertJsonPath('unpaid_jobs.0.customer_phone', '01822000000')
            ->assertJsonPath('unpaid_jobs.0.balance_due', 500)
            ->assertJsonCount(2, 'delivered_jobs');
    }

    public function test_staff_cannot_see_jobs_from_branches_they_are_not_assigned_to(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', $this->intake())->json();

        $this->actingAsRole(Role::Staff, [$this->warehouse]);

        $this->tenantJson('GET', "/api/service-jobs/{$job['id']}")->assertForbidden();
        $this->tenantJson('POST', '/api/service-jobs', $this->intake())->assertUnprocessable()->assertJsonValidationErrors('branch_id');
    }
}
