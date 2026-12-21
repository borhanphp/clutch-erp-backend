<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Company;
use App\Models\Payment;
use App\Models\Product;
use App\Support\Barcode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class BarcodeScanTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
    }

    public function test_a_scanned_code_finds_the_product_by_exact_barcode_then_by_sku(): void
    {
        $charger = $this->product(['name' => 'Fast charger', 'barcode' => '8901234567890']);
        $case = $this->product(['name' => 'Phone case', 'sku' => 'CASE-01', 'barcode' => null]);
        $this->stockUp($this->store, $charger, 7, 300);

        $this->tenantJson('GET', '/api/products/scan?code=8901234567890&branch_id='.$this->store->id)
            ->assertOk()
            ->assertJsonPath('id', $charger->id)
            ->assertJsonPath('on_hand', 7);

        // Labels for products without a barcode carry the SKU, in any case.
        $this->tenantJson('GET', '/api/products/scan?code=case-01')->assertOk()->assertJsonPath('id', $case->id);

        // Scans must match a whole code, never part of one.
        $this->tenantJson('GET', '/api/products/scan?code=890123')->assertNotFound();
    }

    public function test_label_sheets_load_the_chosen_products_with_their_barcodes(): void
    {
        $charger = $this->product(['name' => 'Charger', 'barcode' => '8901234567890']);
        $case = $this->product(['name' => 'Case', 'barcode' => null]);
        $this->product(['name' => 'Not chosen']);

        $this->tenantJson('GET', "/api/products/lookup?ids={$charger->id},{$case->id}")
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.name', 'Case')
            ->assertJsonPath('0.barcode', null)
            ->assertJsonPath('1.barcode', '8901234567890');
    }

    public function test_inactive_products_cannot_be_scanned_for_sale(): void
    {
        $this->product(['barcode' => '2000000000015', 'is_active' => false]);

        $this->tenantJson('GET', '/api/products/scan?code=2000000000015')->assertUnprocessable();
    }

    public function test_a_barcode_belongs_to_one_product_per_company(): void
    {
        $this->product(['barcode' => '8901234567890']);
        $otherCompany = Company::factory()->create();
        $theirs = Product::factory()->for($otherCompany)->create(['barcode' => '5012345678900']);

        $this->tenantJson('POST', '/api/products', [
            'name' => 'Copy', 'sku' => 'COPY-1', 'barcode' => '8901234567890', 'cost_price' => 1, 'sell_price' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors(['barcode' => 'Another product already has this barcode.']);

        // Another company's barcodes are theirs alone: reusing one is fine, and scans never cross over.
        $this->tenantJson('GET', '/api/products/scan?code=5012345678900')->assertNotFound();
        $this->tenantJson('POST', '/api/products', [
            'name' => 'Ours', 'sku' => 'OURS-1', 'barcode' => $theirs->barcode, 'cost_price' => 1, 'sell_price' => 2,
        ])->assertCreated();
    }

    public function test_generated_barcodes_are_valid_in_store_ean13_codes(): void
    {
        $barcode = $this->tenantJson('GET', '/api/products/next-barcode')->assertOk()->json('barcode');

        $this->assertMatchesRegularExpression('/^2\d{12}$/', $barcode);
        $this->assertSame((int) $barcode[12], Barcode::ean13CheckDigit(substr($barcode, 0, 12)));
        $this->assertSame(1, Barcode::ean13CheckDigit('400638133393')); // a published EAN-13: 4006381333931
    }

    public function test_a_scanned_slip_or_imei_finds_the_service_job(): void
    {
        $old = $this->receiveDevice();
        $this->tenantJson('POST', "/api/service-jobs/{$old['id']}/cancel")->assertOk();
        $open = $this->receiveDevice();

        $this->tenantJson('GET', '/api/service-jobs/scan?code='.strtolower($old['number']))
            ->assertOk()
            ->assertJsonPath('id', $old['id']);

        // The same phone brought in twice: the IMEI opens the job that is still open.
        $this->tenantJson('GET', '/api/service-jobs/scan?code=356789104512345')
            ->assertOk()
            ->assertJsonPath('id', $open['id'])
            ->assertJsonPath('status', 'received');

        $this->tenantJson('GET', '/api/service-jobs/scan?code=JOB-999999')->assertNotFound();
    }

    public function test_delivery_records_how_the_customer_paid(): void
    {
        $job = $this->receiveDevice(['service_charge' => 800, 'advance_paid' => 300]);
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertOk();

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 500, 'method' => 'mobile_banking', 'reference' => 'TX81234'])
            ->assertOk()
            ->assertJsonPath('status', 'delivered')
            ->assertJsonPath('payments.0.method', 'mobile_banking')
            ->assertJsonPath('payments.0.amount', 500)
            ->assertJsonPath('payments.0.reference', 'TX81234');

        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 0, 'method' => 'barter'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('method');

        $this->assertSame(1, Payment::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function receiveDevice(array $overrides = []): array
    {
        return $this->tenantJson('POST', '/api/service-jobs', [
            'branch_id' => $this->store->id,
            'received_date' => now()->toDateString(),
            'customer_name' => 'Rahim Uddin',
            'customer_phone' => '01711000000',
            'device_brand' => 'Samsung',
            'imei_1' => '356789104512345',
            'problem' => 'Not charging',
            ...$overrides,
        ])->assertCreated()->json();
    }
}
