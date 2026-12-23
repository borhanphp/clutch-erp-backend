<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\MoneyAccount;
use App\Models\Product;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class AccountsTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private Product $charger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpTenant();
        $this->actingAsRole(Role::CompanyAdmin);

        $this->charger = $this->product(['name' => 'Charger', 'sell_price' => 1000, 'cost_price' => 600, 'tax_rate' => 0]);
        $this->stockUp($this->store, $this->charger, 20, 600);
    }

    private function balanceOf(string $name): float
    {
        $account = collect($this->tenantJson('GET', '/api/accounts/money-accounts')->assertOk()->json('accounts'))->firstWhere('name', $name);
        $this->assertNotNull($account, "No account named {$name}.");

        return (float) $account['balance'];
    }

    private function sell(array $payments, ?int $customerId = null, int $quantity = 1): array
    {
        return $this->tenantJson('POST', '/api/pos/sales', [
            'branch_id' => $this->store->id,
            'customer_id' => $customerId,
            'items' => [['product_id' => $this->charger->id, 'quantity' => $quantity, 'unit_price' => 1000]],
            'payments' => $payments,
        ])->assertCreated()->json();
    }

    private function account(string $name, string $type, float $opening = 0): MoneyAccount
    {
        return MoneyAccount::query()->create(['company_id' => $this->company->id, 'name' => $name, 'type' => $type, 'opening_balance' => $opening]);
    }

    public function test_till_payments_land_in_the_right_accounts_which_are_created_on_first_use(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 1500], ['method' => 'mobile_banking', 'amount' => 500, 'reference' => 'bKash TX1']], quantity: 2);

        $this->assertSame(1500.0, $this->balanceOf("Cash - {$this->store->name}"));
        $this->assertSame(500.0, $this->balanceOf('Mobile banking'));
        $this->assertEquals(2000, $this->tenantJson('GET', '/api/accounts/money-accounts')->json('total'));

        $cash = MoneyAccount::query()->where('type', 'cash')->sole();
        $this->tenantJson('GET', "/api/accounts/money-accounts/{$cash->id}/entries")
            ->assertOk()
            ->assertJsonPath('entries.data.0.type', 'customer_payment')
            ->assertJsonPath('entries.data.0.amount', 1500)
            ->assertJsonPath('entries.data.0.balance_after', 1500);
    }

    public function test_a_repair_advance_goes_into_the_branch_cash_and_follows_later_changes(): void
    {
        $job = $this->tenantJson('POST', '/api/service-jobs', [
            'branch_id' => $this->store->id, 'received_date' => now()->toDateString(), 'customer_name' => 'Rahim', 'customer_phone' => '01711000000',
            'device_brand' => 'Samsung', 'problem' => 'Screen', 'estimated_cost' => 3000, 'advance_paid' => 1000,
        ])->assertCreated()->json();

        $this->assertSame(1000.0, $this->balanceOf("Cash - {$this->store->name}"));

        $this->tenantJson('PUT', "/api/service-jobs/{$job['id']}", [
            'branch_id' => $this->store->id, 'received_date' => now()->toDateString(), 'customer_name' => 'Rahim', 'customer_phone' => '01711000000',
            'device_brand' => 'Samsung', 'problem' => 'Screen', 'estimated_cost' => 3000, 'advance_paid' => 600,
        ])->assertOk();

        $this->assertSame(600.0, $this->balanceOf("Cash - {$this->store->name}"));
    }

    public function test_customer_dues_from_sales_and_repairs_can_be_collected(): void
    {
        $customer = Customer::factory()->for($this->company)->create(['name' => 'Karim Traders']);
        $sale = $this->sell([['method' => 'cash', 'amount' => 400]], $customer->id);

        $job = $this->tenantJson('POST', '/api/service-jobs', [
            'branch_id' => $this->store->id, 'received_date' => now()->toDateString(), 'customer_name' => 'Rahim', 'customer_phone' => '01711000000',
            'device_brand' => 'Samsung', 'problem' => 'Screen', 'service_charge' => 1500, 'advance_paid' => 500,
        ])->json();
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertOk();
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 200])->assertOk();

        $this->tenantJson('GET', '/api/accounts/receivables')
            ->assertOk()
            ->assertJsonPath('total', 1400)
            ->assertJsonCount(2, 'rows')
            ->assertJsonFragment(['type' => 'sales_order', 'number' => $sale['number'], 'customer_name' => 'Karim Traders', 'paid' => 400, 'due' => 600])
            ->assertJsonFragment(['type' => 'service_job', 'paid' => 700, 'due' => 800]);

        $this->tenantJson('POST', "/api/accounts/receivables/sales_order/{$sale['id']}/collect", ['amount' => 700, 'method' => 'cash'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->tenantJson('POST', "/api/accounts/receivables/sales_order/{$sale['id']}/collect", ['amount' => 600, 'method' => 'bank_transfer', 'reference' => 'DBBL'])
            ->assertCreated()->assertJsonPath('kind', 'due')->assertJsonPath('account.name', 'Bank');
        $this->tenantJson('POST', "/api/accounts/receivables/service_job/{$job['id']}/collect", ['amount' => 300, 'method' => 'cash'])->assertCreated();

        $this->tenantJson('GET', '/api/accounts/receivables')->assertJsonPath('total', 500)->assertJsonCount(1, 'rows');
        $this->tenantJson('GET', "/api/service-jobs/{$job['id']}")->assertJsonPath('balance_due', 500);
        $this->assertSame(600.0, $this->balanceOf('Bank'));
        // 400 at the till + 500 advance + 200 on delivery + 300 collected later.
        $this->assertSame(1400.0, $this->balanceOf("Cash - {$this->store->name}"));
    }

    public function test_suppliers_are_paid_against_purchase_orders(): void
    {
        $supplier = Supplier::factory()->for($this->company)->create(['name' => 'Gadget Wholesale']);
        $bank = $this->account('City Bank', 'bank', 50000);
        $order = $this->tenantJson('POST', '/api/purchase-orders', [
            'branch_id' => $this->store->id, 'supplier_id' => $supplier->id, 'order_date' => now()->toDateString(),
            'items' => [['product_id' => $this->charger->id, 'quantity' => 10, 'unit_cost' => 600, 'tax_rate' => 0]],
        ])->json();

        $this->tenantJson('GET', '/api/accounts/payables')->assertJsonPath('total', 0); // Drafts are not owed yet.
        $this->tenantJson('POST', "/api/purchase-orders/{$order['id']}/order")->assertOk();
        $this->tenantJson('GET', '/api/accounts/payables')->assertJsonPath('total', 6000)->assertJsonPath('by_supplier.0.name', 'Gadget Wholesale');

        $pay = fn (float $amount) => $this->tenantJson('POST', "/api/accounts/payables/{$order['id']}/pay", ['amount' => $amount, 'money_account_id' => $bank->id, 'paid_on' => now()->toDateString()]);
        $pay(7000)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $payment = $pay(4000)->assertCreated()->json();

        $this->tenantJson('GET', '/api/accounts/payables')->assertJsonPath('total', 2000)->assertJsonPath('rows.0.paid', 4000);
        $this->assertSame(46000.0, $this->balanceOf('City Bank'));

        $this->tenantJson('DELETE', "/api/accounts/supplier-payments/{$payment['id']}")->assertOk();
        $this->tenantJson('GET', '/api/accounts/payables')->assertJsonPath('total', 6000);
        $this->assertSame(50000.0, $this->balanceOf('City Bank'));
    }

    public function test_expenses_come_out_of_their_account_and_can_be_changed_or_deleted(): void
    {
        $cash = $this->account('Petty cash', 'cash', 10000);
        $categories = $this->tenantJson('GET', '/api/accounts/expense-categories')->assertOk()->json();
        $this->assertSame(count(ExpenseCategory::DEFAULTS), count($categories));
        $rent = collect($categories)->firstWhere('name', 'Rent');

        $expense = $this->tenantJson('POST', '/api/accounts/expenses', [
            'branch_id' => $this->store->id, 'expense_category_id' => $rent['id'], 'money_account_id' => $cash->id,
            'amount' => 3000, 'spent_on' => now()->toDateString(), 'payee' => 'Landlord',
        ])->assertCreated()->json();
        $this->assertSame(7000.0, $this->balanceOf('Petty cash'));

        $this->tenantJson('PUT', "/api/accounts/expenses/{$expense['id']}", [
            'branch_id' => $this->store->id, 'expense_category_id' => $rent['id'], 'money_account_id' => $cash->id,
            'amount' => 3500, 'spent_on' => now()->toDateString(),
        ])->assertOk();
        $this->assertSame(6500.0, $this->balanceOf('Petty cash'));
        $this->tenantJson('GET', '/api/accounts/expenses')->assertJsonPath('total', 3500)->assertJsonPath('by_category.0.name', 'Rent');

        $this->tenantJson('DELETE', "/api/accounts/expense-categories/{$rent['id']}")->assertUnprocessable();
        $this->tenantJson('DELETE', "/api/accounts/expenses/{$expense['id']}")->assertOk();
        $this->assertSame(10000.0, $this->balanceOf('Petty cash'));
    }

    public function test_money_moves_between_accounts_and_cash_cannot_go_below_zero(): void
    {
        $cash = $this->account('Cash drawer', 'cash', 5000);
        $bank = $this->account('City Bank', 'bank');
        $transfer = fn (float $amount) => $this->tenantJson('POST', '/api/accounts/transfers', [
            'from_account_id' => $cash->id, 'to_account_id' => $bank->id, 'amount' => $amount, 'date' => now()->toDateString(), 'note' => 'Daily banking',
        ]);

        $transfer(6000)->assertUnprocessable()->assertJsonValidationErrors('amount');
        $transfer(4000)->assertCreated();
        $this->tenantJson('POST', "/api/accounts/money-accounts/{$bank->id}/entries", ['direction' => 'out', 'amount' => 500, 'date' => now()->toDateString(), 'description' => 'Owner drawings'])->assertCreated();
        $this->tenantJson('POST', "/api/accounts/money-accounts/{$cash->id}/entries", ['direction' => 'in', 'amount' => 2000, 'date' => now()->toDateString(), 'description' => 'Capital'])->assertCreated();

        $this->assertSame(3000.0, $this->balanceOf('Cash drawer'));
        $this->assertSame(3500.0, $this->balanceOf('City Bank'));
        $this->tenantJson('GET', "/api/accounts/money-accounts/{$cash->id}/entries")
            ->assertJsonPath('entries.data.0.description', 'Capital')
            ->assertJsonPath('entries.data.0.balance_after', 3000)
            ->assertJsonPath('entries.data.1.description', 'Transfer to City Bank - Daily banking')
            ->assertJsonPath('entries.data.1.balance_after', 1000);
    }

    public function test_profit_and_loss_combines_sales_repairs_and_expenses(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 2000]], quantity: 2); // 2000 in, cost 1200

        $job = $this->tenantJson('POST', '/api/service-jobs', [
            'branch_id' => $this->store->id, 'received_date' => now()->toDateString(), 'customer_name' => 'Rahim', 'customer_phone' => '01711000000',
            'device_brand' => 'Samsung', 'problem' => 'Screen', 'service_charge' => 800,
            'items' => [['product_id' => $this->charger->id, 'quantity' => 1, 'unit_price' => 1000]],
        ])->json();
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/complete")->assertOk();
        $this->tenantJson('POST', "/api/service-jobs/{$job['id']}/deliver", ['payment' => 1800])->assertOk(); // 1800 in, parts cost 600

        $cash = MoneyAccount::query()->where('type', 'cash')->sole();
        $category = ExpenseCategory::query()->create(['company_id' => $this->company->id, 'name' => 'Electricity']);
        $this->tenantJson('POST', '/api/accounts/expenses', [
            'branch_id' => $this->store->id, 'expense_category_id' => $category->id, 'money_account_id' => $cash->id, 'amount' => 500, 'spent_on' => now()->toDateString(),
        ])->assertCreated();

        $this->tenantJson('GET', '/api/reports/profit-loss')
            ->assertOk()
            ->assertJsonPath('income.sales', 2000)
            ->assertJsonPath('income.repairs', 1800)
            ->assertJsonPath('income.total', 3800)
            ->assertJsonPath('cost_of_goods.total', 1800)
            ->assertJsonPath('gross_profit', 2000)
            ->assertJsonPath('expenses.total', 500)
            ->assertJsonPath('expenses.by_category.0.name', 'Electricity')
            ->assertJsonPath('net_profit', 1500);
    }

    public function test_staff_cannot_see_the_accounts(): void
    {
        $this->actingAsRole(Role::Staff, [$this->store]);

        $this->tenantJson('GET', '/api/accounts/money-accounts')->assertForbidden();
        $this->tenantJson('GET', '/api/accounts/receivables')->assertForbidden();
        $this->tenantJson('GET', '/api/reports/profit-loss')->assertForbidden();
    }
}
