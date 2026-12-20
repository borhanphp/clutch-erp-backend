<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Organization;
use App\Models\PlatformAdmin;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\PurchaseOrderService;
use App\Services\SalesOrderService;
use App\Services\StockAdjustmentService;
use App\Services\StockTransferService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * One organization, three companies and seven branches with ~75 days of trading
 * history generated through the real inventory services.
 */
class DemoSeeder extends Seeder
{
    private const HISTORY_DAYS = 75;

    private CarbonImmutable $realNow;

    public function __construct(
        private InventoryService $inventory,
        private PurchaseOrderService $purchases,
        private SalesOrderService $sales,
        private StockTransferService $transfers,
        private StockAdjustmentService $adjustments,
    ) {}

    public function run(): void
    {
        mt_srand(20261209);
        $this->realNow = CarbonImmutable::now();

        $organization = Organization::query()->create([
            'name' => 'Clutch Group',
            'legal_name' => 'Clutch Group Holdings Pty Ltd',
            'email' => 'hello@clutch.test',
            'phone' => '+61 2 9000 1000',
            'website' => 'https://clutch.test',
            'address' => 'Level 12, 1 Market Street, Sydney NSW 2000',
            'currency' => 'AUD',
            'timezone' => 'Australia/Sydney',
            'date_format' => 'd M Y',
        ]);

        $admin = User::query()->create([
            'organization_id' => $organization->id,
            'name' => 'Olivia Hart',
            'email' => 'admin@clutch.test',
            'password' => 'password',
            'role' => Role::SuperAdmin,
            'job_title' => 'Group Operations Director',
            'phone' => '+61 400 100 200',
        ]);

        PlatformAdmin::query()->create(['name' => 'Platform Admin', 'email' => 'platform@clutch.test', 'password' => 'password']);

        Auth::setUser($admin);

        foreach ($this->blueprints() as $blueprint) {
            $this->seedCompany($organization, $blueprint);
        }

        Carbon::setTestNow();
    }

    /**
     * @param  array<string, mixed>  $blueprint
     */
    private function seedCompany(Organization $organization, array $blueprint): void
    {
        $company = Company::query()->create([
            'organization_id' => $organization->id,
            ...$blueprint['company'],
        ]);

        $branches = collect($blueprint['branches'])->map(fn (array $branch): Branch => Branch::query()->create([
            'company_id' => $company->id,
            ...$branch,
        ]));

        foreach ($blueprint['users'] as $user) {
            $model = User::query()->create([
                'organization_id' => $organization->id,
                'name' => $user['name'],
                'email' => $user['email'],
                'password' => 'password',
                'role' => $user['role'],
                'job_title' => $user['job_title'],
            ]);

            if ($user['role'] === Role::CompanyAdmin) {
                $model->companies()->attach($company->id);
            } else {
                $assigned = $branches->filter(fn (Branch $branch): bool => in_array($branch->code, $user['branches'], true));
                $model->branches()->attach($assigned->pluck('id'));
                $model->companies()->attach($company->id);
                $assigned->first()?->update(['manager_id' => $user['role'] === Role::BranchManager ? $model->id : null]);
            }
        }

        $units = collect($blueprint['units'])->mapWithKeys(fn (array $unit): array => [
            $unit[1] => Unit::query()->create([
                'company_id' => $company->id,
                'name' => $unit[0],
                'short_name' => $unit[1],
                'allow_decimal' => $unit[2] ?? false,
            ]),
        ]);

        $products = collect();

        foreach ($blueprint['catalog'] as $categoryName => $category) {
            $categoryModel = Category::query()->create([
                'company_id' => $company->id,
                'name' => $categoryName,
                'color' => $category['color'],
            ]);

            foreach ($category['products'] as [$sku, $name, $cost, $price, $unit, $reorder]) {
                $products->push(Product::query()->create([
                    'company_id' => $company->id,
                    'category_id' => $categoryModel->id,
                    'unit_id' => $units[$unit]->id,
                    'sku' => $sku,
                    'barcode' => '93'.str_pad((string) mt_rand(0, 99999999999), 11, '0', STR_PAD_LEFT),
                    'name' => $name,
                    'cost_price' => $cost,
                    'sell_price' => $price,
                    'tax_rate' => 10,
                    'reorder_level' => $reorder,
                    'reorder_quantity' => $reorder * 3,
                ]));
            }
        }

        $suppliers = collect($blueprint['suppliers'])->values()->map(fn (array $supplier, int $index): Supplier => Supplier::query()->create([
            'company_id' => $company->id,
            'code' => sprintf('SUP-%03d', $index + 1),
            ...$supplier,
            'email' => str($supplier['name'])->slug()->append('@supplier.test')->toString(),
            'phone' => '+61 2 '.mt_rand(8000, 9999).' '.mt_rand(1000, 9999),
            'payment_terms' => [14, 30, 45][$index % 3],
        ]));

        $customers = collect($blueprint['customers'])->values()->map(fn (array $customer, int $index): Customer => Customer::query()->create([
            'company_id' => $company->id,
            'code' => sprintf('CUS-%03d', $index + 1),
            ...$customer,
            'email' => str($customer['name'])->slug()->append('@customer.test')->toString(),
            'phone' => '+61 4'.mt_rand(10, 99).' '.mt_rand(100, 999).' '.mt_rand(100, 999),
        ]));

        $this->simulateHistory($company, $branches, $products, $suppliers, $customers);
    }

    /**
     * @param  Collection<int, Branch>  $branches
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, Supplier>  $suppliers
     * @param  Collection<int, Customer>  $customers
     */
    private function simulateHistory(Company $company, Collection $branches, Collection $products, Collection $suppliers, Collection $customers): void
    {
        $warehouse = $branches->firstWhere('type', 'warehouse');
        $stores = $branches->where('type', 'store')->values();
        $start = $this->realNow->subDays(self::HISTORY_DAYS)->setTime(8, 0);

        $this->travelTo($start);

        foreach ($products as $product) {
            $this->inventory->post($warehouse->id, $product, 'opening', $product->reorder_level * mt_rand(4, 7), $product->cost_price, null, 'OPENING', 'Opening balance');

            foreach ($stores as $store) {
                $this->inventory->post($store->id, $product, 'opening', $product->reorder_level * mt_rand(1, 3), $product->cost_price, null, 'OPENING', 'Opening balance');
            }
        }

        for ($offset = self::HISTORY_DAYS - 1; $offset >= 0; $offset--) {
            $day = $this->realNow->subDays($offset)->startOfDay();
            $isRecent = $offset <= 3;
            $purchaseOrder = null;
            $transfer = null;

            // Morning: raise the weekly warehouse replenishment and dispatch store transfers.
            if ($offset % 7 === 3) {
                $this->travelTo($day->setTime(8, mt_rand(0, 29)));
                $purchaseOrder = $this->seedPurchaseOrder($company, $warehouse, $products, $suppliers, $day);
            }

            if ($offset % 3 === 0 && $stores->isNotEmpty()) {
                $this->travelTo($day->setTime(8, mt_rand(30, 59)));
                $transfer = $this->seedTransfer($company, $warehouse, $stores[intdiv($offset, 3) % $stores->count()], $products);
            }

            // Trading hours across all branches, busier on weekdays.
            $ordersToday = $day->isWeekend() ? mt_rand(1, 2) : mt_rand(2, 4);
            $times = collect(range(1, $ordersToday))->map(fn (): int => mt_rand(9 * 60, 17 * 60))->sort()->values();

            foreach ($times as $i => $minutes) {
                $this->travelTo($day->addMinutes($minutes));
                $branch = $branches[mt_rand(0, $branches->count() - 1)];
                $this->seedSalesOrder($company, $branch, $products, $customers, $isRecent && $i === 0 ? 'confirmed' : 'fulfilled');
            }

            // Evening: deliveries arrive. Recent orders are still with the supplier or in transit.
            if ($purchaseOrder !== null && $offset > 3) {
                $this->travelTo($day->setTime(18, mt_rand(0, 59)));

                if ($offset <= 10) {
                    $first = $purchaseOrder->items()->first();
                    $this->purchases->receive($purchaseOrder, [$first->id => $first->quantity], 'First delivery');
                } else {
                    $this->purchases->receiveAll($purchaseOrder, 'Delivered in full');
                }
            }

            if ($transfer !== null && $offset > 0) {
                $this->travelTo($day->setTime(19, mt_rand(0, 59)));
                $this->transfers->receive($transfer);
            }

            if ($offset % 18 === 9) {
                $this->travelTo($day->setTime(20, 0));
                $this->seedAdjustment($company, $branches[mt_rand(0, $branches->count() - 1)], $products);
            }
        }

        // A couple of drafts so every status shows up.
        $this->travelTo($this->realNow->subMinutes(30));
        $this->seedSalesOrder($company, $stores->first() ?? $warehouse, $products, $customers, 'draft');
        $this->purchases->save(null, [
            'branch_id' => $warehouse->id,
            'supplier_id' => $suppliers->random()->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addDays(10)->toDateString(),
            'notes' => 'Draft for review before sending.',
            'items' => $products->random(3)->map(fn (Product $product): array => [
                'product_id' => $product->id,
                'quantity' => $product->reorder_quantity,
                'unit_cost' => $product->cost_price,
                'tax_rate' => 10,
            ])->values()->all(),
        ], $company->id);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, Supplier>  $suppliers
     */
    private function seedPurchaseOrder(Company $company, Branch $warehouse, Collection $products, Collection $suppliers, CarbonImmutable $day): PurchaseOrder
    {
        $lines = $products->random(min($products->count(), mt_rand(4, 7)))->map(fn (Product $product): array => [
            'product_id' => $product->id,
            'quantity' => $product->reorder_quantity * mt_rand(1, 2),
            'unit_cost' => round($product->cost_price * (mt_rand(94, 106) / 100), 2),
            'tax_rate' => 10,
        ])->values()->all();

        $order = $this->purchases->save(null, [
            'branch_id' => $warehouse->id,
            'supplier_id' => $suppliers->random()->id,
            'order_date' => $day->toDateString(),
            'expected_date' => $day->addDays(5)->toDateString(),
            'supplier_reference' => 'INV-'.mt_rand(10000, 99999),
            'shipping' => mt_rand(0, 1) ? mt_rand(40, 180) : 0,
            'items' => $lines,
        ], $company->id);

        return $this->purchases->markOrdered($order);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @param  Collection<int, Customer>  $customers
     */
    private function seedSalesOrder(Company $company, Branch $branch, Collection $products, Collection $customers, string $status): void
    {
        $lines = [];

        foreach ($products->random(min($products->count(), mt_rand(1, 4))) as $product) {
            $available = $this->inventory->availableQuantity($branch->id, $product->id);
            $quantity = min((int) floor($available), mt_rand(1, max(1, (int) ($product->reorder_level / 2))));

            if ($quantity <= 0) {
                continue;
            }

            $lines[] = [
                'product_id' => $product->id,
                'quantity' => $quantity,
                'unit_price' => $product->sell_price,
                'discount' => mt_rand(0, 9) === 0 ? round($product->sell_price * $quantity * 0.05, 2) : 0,
                'tax_rate' => 10,
            ];
        }

        if ($lines === []) {
            return;
        }

        $order = $this->sales->save(null, [
            'branch_id' => $branch->id,
            'customer_id' => mt_rand(0, 4) === 0 ? null : $customers->random()->id,
            'order_date' => now()->toDateString(),
            'customer_reference' => mt_rand(0, 2) === 0 ? 'PO-'.mt_rand(1000, 9999) : null,
            'items' => $lines,
        ], $company->id);

        try {
            match ($status) {
                'confirmed' => $this->sales->confirm($order),
                'fulfilled' => $this->sales->fulfil($order),
                default => null,
            };
        } catch (ValidationException) {
            // Stock moved between picking and fulfilment; leave the order as a draft.
        }
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function seedTransfer(Company $company, Branch $from, Branch $to, Collection $products): ?StockTransfer
    {
        // Pull model: top the store up to roughly 2.5x reorder level for anything running low.
        $items = $products
            ->map(function (Product $product) use ($from, $to): array {
                $atStore = $this->inventory->availableQuantity($to->id, $product->id);
                $atSource = $this->inventory->availableQuantity($from->id, $product->id);
                $wanted = $atStore < $product->reorder_level * 1.5 ? $product->reorder_level * 2.5 - $atStore : 0;

                return [
                    'product_id' => $product->id,
                    'quantity' => (int) min(floor($atSource / 2), ceil($wanted)),
                ];
            })
            ->filter(fn (array $item): bool => $item['quantity'] > 0)
            ->values()
            ->all();

        if ($items === []) {
            return null;
        }

        $transfer = $this->transfers->save(null, [
            'from_branch_id' => $from->id,
            'to_branch_id' => $to->id,
            'transfer_date' => now()->toDateString(),
            'notes' => 'Scheduled store replenishment',
            'items' => $items,
        ], $company->id);

        return $this->transfers->dispatch($transfer);
    }

    /**
     * @param  Collection<int, Product>  $products
     */
    private function seedAdjustment(Company $company, Branch $branch, Collection $products): void
    {
        $reason = ['damage', 'count', 'expired', 'found'][mt_rand(0, 3)];
        $items = [];

        foreach ($products->random(min($products->count(), mt_rand(1, 3))) as $product) {
            $available = $this->inventory->availableQuantity($branch->id, $product->id);
            $quantity = $reason === 'found' ? mt_rand(1, 4) : -min((int) floor($available), mt_rand(1, 3));

            if ($quantity !== 0) {
                $items[] = ['product_id' => $product->id, 'quantity' => $quantity];
            }
        }

        if ($items === []) {
            return;
        }

        $this->adjustments->create([
            'branch_id' => $branch->id,
            'reason' => $reason,
            'adjustment_date' => now()->toDateString(),
            'notes' => match ($reason) {
                'damage' => 'Damaged in handling',
                'count' => 'Cycle count variance',
                'expired' => 'Past best-before date',
                default => 'Found during stocktake',
            },
            'items' => $items,
        ], $company->id);
    }

    /**
     * Freeze the clock so documents and ledger entries carry historical timestamps, never in the future.
     */
    private function travelTo(CarbonImmutable $moment): void
    {
        Carbon::setTestNow($moment->min($this->realNow));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blueprints(): array
    {
        return [
            [
                'company' => [
                    'name' => 'Apex Electronics', 'code' => 'APX', 'legal_name' => 'Apex Electronics Pty Ltd',
                    'tax_number' => '51 824 753 556', 'email' => 'ops@apex.test', 'phone' => '+61 2 9100 2000',
                    'address' => '88 George Street, Sydney NSW', 'color' => '#2f6aa8',
                ],
                'branches' => [
                    ['name' => 'Sydney Distribution Centre', 'code' => 'SYD-DC', 'type' => 'warehouse', 'city' => 'Sydney', 'address' => '14 Bourke Road, Alexandria NSW'],
                    ['name' => 'Parramatta Store', 'code' => 'PAR', 'type' => 'store', 'city' => 'Parramatta', 'address' => '159 Church Street, Parramatta NSW'],
                    ['name' => 'Melbourne CBD Store', 'code' => 'MEL', 'type' => 'store', 'city' => 'Melbourne', 'address' => '300 Collins Street, Melbourne VIC'],
                ],
                'users' => [
                    ['name' => 'Marcus Chen', 'email' => 'apex.admin@clutch.test', 'role' => Role::CompanyAdmin, 'job_title' => 'General Manager'],
                    ['name' => 'Priya Nair', 'email' => 'manager@clutch.test', 'role' => Role::BranchManager, 'job_title' => 'Warehouse Manager', 'branches' => ['SYD-DC', 'PAR']],
                    ['name' => 'Liam Walker', 'email' => 'staff@clutch.test', 'role' => Role::Staff, 'job_title' => 'Store Associate', 'branches' => ['PAR']],
                ],
                'units' => [['Piece', 'pcs'], ['Box', 'box'], ['Pack', 'pk']],
                'catalog' => [
                    'Laptops' => ['color' => '#2f6aa8', 'products' => [
                        ['APX-LT-1401', 'Nimbus 14" Ultrabook i7 16GB', 1180, 1799, 'pcs', 6],
                        ['APX-LT-1502', 'Vector 15" Creator Laptop RTX', 1640, 2499, 'pcs', 4],
                        ['APX-LT-1303', 'Featherlite 13" Chromebook', 310, 499, 'pcs', 10],
                    ]],
                    'Phones & Tablets' => ['color' => '#0ea5e9', 'products' => [
                        ['APX-PH-2001', 'Orion X5 Smartphone 256GB', 720, 1149, 'pcs', 8],
                        ['APX-PH-2002', 'Orion Lite Smartphone 128GB', 340, 549, 'pcs', 12],
                        ['APX-TB-2101', 'Slate 11" Tablet Wi-Fi', 420, 699, 'pcs', 6],
                    ]],
                    'Audio' => ['color' => '#f43f5e', 'products' => [
                        ['APX-AU-3001', 'Pulse ANC Wireless Headphones', 160, 299, 'pcs', 10],
                        ['APX-AU-3002', 'Pulse Buds True Wireless', 72, 149, 'pcs', 20],
                        ['APX-AU-3003', 'Boom Mini Bluetooth Speaker', 38, 79, 'pcs', 15],
                    ]],
                    'Accessories' => ['color' => '#f59e0b', 'products' => [
                        ['APX-AC-4001', 'USB-C 65W GaN Charger', 24, 59, 'pcs', 30],
                        ['APX-AC-4002', 'Braided USB-C Cable 2m', 5.5, 19, 'pcs', 60],
                        ['APX-AC-4003', 'MagSafe Compatible Power Bank 10K', 29, 69, 'pcs', 20],
                        ['APX-AC-4004', 'Ergo Wireless Mouse', 21, 49, 'pcs', 20],
                        ['APX-AC-4005', 'Screen Protector 3-Pack', 4, 24, 'pk', 40],
                    ]],
                    'Smart Home' => ['color' => '#10b981', 'products' => [
                        ['APX-SH-5001', 'Halo Smart Speaker', 58, 119, 'pcs', 10],
                        ['APX-SH-5002', 'Glow Smart Bulb 4-Pack', 32, 69, 'box', 15],
                    ]],
                ],
                'suppliers' => [
                    ['name' => 'Pacific Tech Distribution', 'contact_person' => 'Grace Liu', 'city' => 'Sydney'],
                    ['name' => 'Southern Cross Components', 'contact_person' => 'Daniel Moore', 'city' => 'Melbourne'],
                    ['name' => 'Harbour Mobile Wholesale', 'contact_person' => 'Aisha Rahman', 'city' => 'Sydney'],
                ],
                'customers' => [
                    ['name' => 'Northshore Consulting', 'contact_person' => 'Ben Taylor', 'city' => 'Chatswood'],
                    ['name' => 'Bright Path Schools', 'contact_person' => 'Emma Wilson', 'city' => 'Parramatta'],
                    ['name' => 'Kestrel Legal Partners', 'contact_person' => 'Oscar Patel', 'city' => 'Sydney'],
                    ['name' => 'Laneway Creative Studio', 'contact_person' => 'Mia Thompson', 'city' => 'Melbourne'],
                    ['name' => 'Summit Health Clinics', 'contact_person' => 'Noah Kim', 'city' => 'Ryde'],
                ],
            ],
            [
                'company' => [
                    'name' => 'Greenleaf Foods', 'code' => 'GLF', 'legal_name' => 'Greenleaf Foods Pty Ltd',
                    'tax_number' => '63 117 902 441', 'email' => 'orders@greenleaf.test', 'phone' => '+61 2 9555 3300',
                    'address' => '5 Produce Lane, Flemington NSW', 'color' => '#55702a',
                ],
                'branches' => [
                    ['name' => 'Flemington Central Kitchen', 'code' => 'FLM', 'type' => 'warehouse', 'city' => 'Flemington', 'address' => '5 Produce Lane, Flemington NSW'],
                    ['name' => 'Bondi Market Outlet', 'code' => 'BON', 'type' => 'store', 'city' => 'Bondi', 'address' => '42 Hall Street, Bondi NSW'],
                ],
                'users' => [
                    ['name' => 'Sofia Rossi', 'email' => 'greenleaf.admin@clutch.test', 'role' => Role::CompanyAdmin, 'job_title' => 'Operations Manager'],
                    ['name' => 'Jack Murphy', 'email' => 'bondi.manager@clutch.test', 'role' => Role::BranchManager, 'job_title' => 'Outlet Manager', 'branches' => ['BON']],
                ],
                'units' => [['Kilogram', 'kg', true], ['Bottle', 'btl'], ['Jar', 'jar'], ['Case', 'case']],
                'catalog' => [
                    'Pantry' => ['color' => '#f59e0b', 'products' => [
                        ['GLF-PN-101', 'Cold-Pressed Extra Virgin Olive Oil 1L', 9.8, 18.5, 'btl', 30],
                        ['GLF-PN-102', 'Organic Raw Honey 500g', 6.2, 13.9, 'jar', 25],
                        ['GLF-PN-103', 'Sourdough Flour Stone-Milled', 2.1, 5.4, 'kg', 50],
                        ['GLF-PN-104', 'Smoked Paprika Tin 80g', 2.4, 6.5, 'jar', 20],
                    ]],
                    'Beverages' => ['color' => '#0ea5e9', 'products' => [
                        ['GLF-BV-201', 'Single Origin Coffee Beans', 21, 42, 'kg', 20],
                        ['GLF-BV-202', 'Sparkling Yuzu Soda 24-Case', 26, 54, 'case', 12],
                        ['GLF-BV-203', 'Cold Brew Concentrate 1L', 7.5, 16, 'btl', 18],
                    ]],
                    'Fresh Produce' => ['color' => '#10b981', 'products' => [
                        ['GLF-FP-301', 'Heirloom Tomatoes', 4.2, 9.9, 'kg', 25],
                        ['GLF-FP-302', 'Hass Avocados Tray', 18, 34, 'case', 10],
                        ['GLF-FP-303', 'Baby Spinach Bulk', 6.5, 14, 'kg', 15],
                    ]],
                    'Dairy & Deli' => ['color' => '#a855f7', 'products' => [
                        ['GLF-DD-401', 'Aged Cheddar Wheel', 14, 29, 'kg', 12],
                        ['GLF-DD-402', 'Greek Yoghurt Tub 1kg', 3.6, 7.9, 'jar', 30],
                    ]],
                ],
                'suppliers' => [
                    ['name' => 'Hunter Valley Growers Co-op', 'contact_person' => 'Lucy Evans', 'city' => 'Cessnock'],
                    ['name' => 'Coastal Dairy Collective', 'contact_person' => 'Tom Fraser', 'city' => 'Kiama'],
                    ['name' => 'Spice Route Imports', 'contact_person' => 'Ravi Singh', 'city' => 'Sydney'],
                ],
                'customers' => [
                    ['name' => 'Saltwater Cafe', 'contact_person' => 'Zoe Martin', 'city' => 'Bondi'],
                    ['name' => 'The Corner Bistro', 'contact_person' => 'Henry Clarke', 'city' => 'Surry Hills'],
                    ['name' => 'Harvest Table Catering', 'contact_person' => 'Chloe Adams', 'city' => 'Newtown'],
                    ['name' => 'Little Sprout Childcare', 'contact_person' => 'Ella Brown', 'city' => 'Randwick'],
                ],
            ],
            [
                'company' => [
                    'name' => 'Ironclad Hardware', 'code' => 'ICH', 'legal_name' => 'Ironclad Hardware Supplies Pty Ltd',
                    'tax_number' => '47 609 338 120', 'email' => 'trade@ironclad.test', 'phone' => '+61 7 3300 4400',
                    'address' => '220 Kingsford Smith Drive, Brisbane QLD', 'color' => '#c05621',
                ],
                'branches' => [
                    ['name' => 'Brisbane Trade Depot', 'code' => 'BNE', 'type' => 'warehouse', 'city' => 'Brisbane', 'address' => '220 Kingsford Smith Drive, Hamilton QLD'],
                    ['name' => 'Gold Coast Trade Centre', 'code' => 'GC', 'type' => 'store', 'city' => 'Gold Coast', 'address' => '17 Ashmore Road, Bundall QLD'],
                ],
                'users' => [
                    ['name' => 'Ethan Brooks', 'email' => 'ironclad.admin@clutch.test', 'role' => Role::CompanyAdmin, 'job_title' => 'Managing Director'],
                ],
                'units' => [['Piece', 'pcs'], ['Box', 'box'], ['Pack', 'pk'], ['Metre', 'm', true], ['Litre', 'L', true]],
                'catalog' => [
                    'Power Tools' => ['color' => '#f97316', 'products' => [
                        ['ICH-PT-01', 'Brushless Hammer Drill 18V', 145, 279, 'pcs', 6],
                        ['ICH-PT-02', 'Impact Driver 18V Skin', 98, 189, 'pcs', 8],
                        ['ICH-PT-03', 'Circular Saw 185mm', 120, 229, 'pcs', 5],
                        ['ICH-PT-04', '5.0Ah Battery Twin Pack', 110, 219, 'pk', 10],
                    ]],
                    'Fasteners' => ['color' => '#64748b', 'products' => [
                        ['ICH-FS-11', 'Galvanised Decking Screws 1000pk', 32, 64, 'box', 25],
                        ['ICH-FS-12', 'Masonry Anchors M10 50pk', 18, 39, 'box', 20],
                        ['ICH-FS-13', 'Stainless Bolts M8 Assorted', 24, 52, 'box', 15],
                    ]],
                    'Paint & Finishes' => ['color' => '#ec4899', 'products' => [
                        ['ICH-PF-21', 'Exterior Acrylic Low Sheen 10L', 72, 139, 'pcs', 12],
                        ['ICH-PF-22', 'Timber Decking Oil 4L', 38, 79, 'pcs', 14],
                    ]],
                    'Safety' => ['color' => '#eab308', 'products' => [
                        ['ICH-SF-31', 'Hi-Vis Safety Vest', 6, 18, 'pcs', 40],
                        ['ICH-SF-32', 'Impact Safety Glasses', 4.5, 14, 'pcs', 40],
                        ['ICH-SF-33', 'Cut Resistant Gloves (Pair)', 7, 19, 'pcs', 30],
                    ]],
                ],
                'suppliers' => [
                    ['name' => 'Torque Tools Australia', 'contact_person' => 'Sam Wright', 'city' => 'Brisbane'],
                    ['name' => 'BuildRight Fixings', 'contact_person' => 'Kate O\'Neill', 'city' => 'Ipswich'],
                ],
                'customers' => [
                    ['name' => 'Redline Constructions', 'contact_person' => 'Josh Bennett', 'city' => 'Southport'],
                    ['name' => 'Bayside Builders Group', 'contact_person' => 'Hannah Lee', 'city' => 'Wynnum'],
                    ['name' => 'Sunshine Property Maintenance', 'contact_person' => 'Luke Harris', 'city' => 'Robina'],
                ],
            ],
        ];
    }
}
