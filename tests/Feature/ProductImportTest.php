<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\BranchStock;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $options
     */
    private function import(array $rows, array $options = []): TestResponse
    {
        return $this->tenantJson('POST', '/api/products/import', ['rows' => $rows, ...$options]);
    }

    public function test_a_preview_reports_what_would_happen_without_saving_anything(): void
    {
        $this->import([
            ['SKU' => 'scr-13', 'Product Name' => 'iPhone 13 screen', 'Category' => 'Screens', 'Unit' => 'pcs', 'Cost' => '2,500', 'Selling Price' => '৳3,500', 'Colour' => 'Black'],
        ], ['dry_run' => true])
            ->assertOk()
            ->assertJson([
                'imported' => false,
                'can_import' => true,
                'created' => 1,
                'errors' => 0,
                'new_categories' => ['Screens'],
                'new_units' => ['pcs'],
                'ignored_columns' => ['Colour'],
                'rows' => [['line' => 2, 'action' => 'create', 'sku' => 'SCR-13', 'name' => 'iPhone 13 screen']],
            ]);

        $this->assertSame(0, Product::query()->count());
        $this->assertSame(0, Category::query()->count());
    }

    public function test_it_creates_products_with_their_category_unit_and_opening_stock(): void
    {
        $this->import([
            ['sku' => 'SCR-13', 'name' => 'iPhone 13 screen', 'category' => 'Screens', 'unit' => 'pcs', 'cost_price' => '2500', 'sell_price' => '3500', 'opening_stock' => '4', 'barcode' => '8901234567890'],
            ['sku' => '', 'name' => 'Charging port', 'category' => 'screens', 'sell_price' => '300'],
            ['sku' => '', 'name' => '', 'sell_price' => ''],
        ], ['branch_id' => $this->store->id])
            ->assertOk()
            ->assertJson(['imported' => true, 'created' => 2]);

        $screen = Product::query()->where('sku', 'SCR-13')->sole();
        $this->assertSame(['iPhone 13 screen', '8901234567890', 2500.0, 3500.0], [$screen->name, $screen->barcode, $screen->cost_price, $screen->sell_price]);
        $this->assertSame('Screens', $screen->category->name);
        $this->assertSame('pcs', $screen->unit->short_name);

        $port = Product::query()->where('name', 'Charging port')->sole();
        $this->assertSame($screen->category_id, $port->category_id, 'Categories match whatever the case.');
        $this->assertMatchesRegularExpression('/^P\d{5}$/', $port->sku);
        $this->assertSame(0.0, $port->cost_price);

        $this->assertEquals(4, BranchStock::query()->where('branch_id', $this->store->id)->where('product_id', $screen->id)->value('quantity'));
        $this->assertSame('opening', StockMovement::query()->where('product_id', $screen->id)->value('type'));
    }

    public function test_existing_products_are_skipped_unless_updates_are_asked_for(): void
    {
        $existing = $this->product(['sku' => 'SCR-13', 'name' => 'Old name', 'sell_price' => 100, 'cost_price' => 60]);
        $row = ['sku' => 'scr-13', 'name' => 'iPhone 13 screen', 'sell_price' => '3500', 'cost_price' => '', 'opening_stock' => '5'];

        $this->import([$row])->assertStatus(422)->assertJson(['skipped' => 1, 'created' => 0]);
        $this->assertSame('Old name', $existing->fresh()->name);

        $this->import([$row], ['update_existing' => true, 'branch_id' => $this->store->id])
            ->assertOk()
            ->assertJson(['updated' => 1, 'rows' => [['action' => 'update', 'notes' => ['Opening stock is only added to new products, so it is ignored here. Use a stock adjustment instead.']]]]);

        $existing->refresh();
        $this->assertSame(['iPhone 13 screen', 3500.0, 60.0], [$existing->name, $existing->sell_price, $existing->cost_price], 'Blank cells keep the current value.');
        $this->assertSame(0, StockMovement::query()->count());
        $this->assertSame(1, Product::query()->count());
    }

    public function test_a_file_with_errors_is_not_imported_at_all(): void
    {
        $this->product(['barcode' => '1111']);

        $this->import([
            ['sku' => 'A1', 'name' => 'Good row', 'sell_price' => '10'],
            ['sku' => 'A1', 'name' => 'Same SKU', 'sell_price' => '10'],
            ['sku' => 'A2', 'name' => 'Taken barcode', 'sell_price' => '10', 'barcode' => '1111'],
            ['sku' => 'A3', 'name' => 'Excel mangled', 'sell_price' => '10', 'barcode' => '8.90123E+12'],
            ['sku' => 'A4', 'name' => 'No price'],
            ['sku' => 'A5', 'name' => 'Bad price', 'sell_price' => 'abc', 'active' => 'maybe'],
        ])
            ->assertStatus(422)
            ->assertJson(['imported' => false, 'errors' => 5, 'rows' => [
                ['line' => 2, 'action' => 'create'],
                ['line' => 3, 'action' => 'error', 'errors' => ['SKU A1 is also on line 2.']],
                ['line' => 4, 'action' => 'error', 'errors' => ['Another product already has the barcode 1111.']],
                ['line' => 5, 'action' => 'error'],
                ['line' => 6, 'action' => 'error', 'errors' => ['Sell price is missing.']],
                ['line' => 7, 'action' => 'error', 'errors' => ['Sell price "abc" is not a number.', 'Active "maybe" should be yes or no.']],
            ]]);

        $this->assertSame(1, Product::query()->count());
    }

    public function test_opening_stock_needs_a_branch(): void
    {
        $this->import([['name' => 'Cable', 'sell_price' => '50', 'qty' => '10']], ['dry_run' => true])
            ->assertOk()
            ->assertJson(['can_import' => false, 'messages' => ['Some rows have opening stock. Choose the branch it goes to.']]);
    }

    public function test_it_reuses_units_by_short_or_full_name(): void
    {
        $unit = Unit::query()->create(['company_id' => $this->company->id, 'name' => 'Pieces', 'short_name' => 'pcs']);

        $this->import([
            ['name' => 'Cable', 'sell_price' => '50', 'unit' => 'PCS'],
            ['name' => 'Charger', 'sell_price' => '90', 'unit' => 'pieces'],
        ])->assertOk()->assertJson(['new_units' => []]);

        $this->assertSame([$unit->id, $unit->id], Product::query()->pluck('unit_id')->all());
    }

    public function test_staff_cannot_import(): void
    {
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->import([['name' => 'Cable', 'sell_price' => '50']])->assertForbidden();
    }
}
