<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Services\AutoReorderService;
use App\Services\ReorderPlanner;
use App\Support\Forecasting\DemandForecaster;
use App\Support\Forecasting\Forecast;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Demand forecasts, the reorder plan, and automatic purchase orders.
 */
class ReorderController extends Controller
{
    public function __construct(
        private ReorderPlanner $planner,
        private AutoReorderService $autoReorder,
    ) {}

    /**
     * Every product/branch in scope with its forecast, reorder point and suggested order.
     */
    public function plan(Request $request): JsonResponse
    {
        $company = $this->company();
        $lines = $this->planner->plan($company, $this->context()->branchIds);

        $search = mb_strtolower(trim((string) $request->string('search')));

        if ($search !== '') {
            $lines = $lines->filter(fn (array $line): bool => str_contains(mb_strtolower($line['name']), $search) || str_contains(mb_strtolower($line['sku']), $search));
        }

        $ranked = $lines->sortBy([
            fn (array $a, array $b): int => $this->statusRank($a['status']) <=> $this->statusRank($b['status']),
            fn (array $a, array $b): int => ($a['days_of_cover'] ?? INF) <=> ($b['days_of_cover'] ?? INF),
            fn (array $a, array $b): int => strcmp($a['name'], $b['name']),
        ])->values();

        $toOrder = $lines->where('needs_order', true);
        $reliable = $lines->filter(fn (array $line): bool => $line['accuracy'] !== null && $line['forecast_30'] > 0);
        $weight = $reliable->sum('forecast_30');

        return response()->json([
            'lines' => $ranked,
            'summary' => [
                'lines' => $lines->count(),
                'out' => $lines->where('status', 'out')->count(),
                'urgent' => $lines->where('status', 'urgent')->count(),
                'reorder' => $lines->where('status', 'reorder')->count(),
                'soon' => $lines->where('status', 'soon')->count(),
                'needs_order' => $toOrder->count(),
                'order_value' => round($toOrder->sum('estimated_cost'), 2),
                'auto_products' => Product::query()->forCompany($company->id)->where('is_active', true)->where('auto_reorder', true)->count(),
                'auto_drafts' => PurchaseOrder::query()->forCompany($company->id)
                    ->whereIn('branch_id', $this->context()->branchIds)
                    ->where('source', 'auto')
                    ->where('status', 'draft')
                    ->count(),
                // Demand-weighted, so fast movers count for more than items that sell once a quarter.
                'accuracy' => $weight > 0 ? round($reliable->sum(fn (array $line): float => $line['accuracy'] * $line['forecast_30']) / $weight, 1) : null,
                'forecasted' => $lines->where('method', '!=', Forecast::INSUFFICIENT)->count(),
            ],
            'settings' => $this->settingsPayload($company),
        ]);
    }

    /**
     * Demand history, the forecast with an 80% band, and how each model scored, per branch.
     */
    public function product(Product $product): JsonResponse
    {
        abort_unless($product->company_id === $this->companyId(), 404);

        $lines = $this->planner->plan($this->company(), $this->context()->branchIds, [$product->id], includeHistory: true);
        $band = DemandForecaster::zScore(90); // two-sided 80% interval

        return response()->json($lines->map(function (array $line) use ($band): array {
            /** @var Forecast $forecast */
            $forecast = $line['forecast'];
            $history = $line['history'];
            $tomorrow = CarbonImmutable::today()->addDay();

            $past = [];

            if ($history !== null) {
                foreach (array_slice($history['series'], -90, null, true) as $offset => $value) {
                    $past[] = ['date' => $history['start']->addDays($offset)->toDateString(), 'demand' => $value, 'stocked_out' => $value === null];
                }
            }

            $future = [];

            foreach (array_slice($forecast->daily, 0, 30) as $offset => $value) {
                $future[] = [
                    'date' => $tomorrow->addDays($offset)->toDateString(),
                    'forecast' => round($value, 3),
                    'low' => round(max(0, $value - $band * $forecast->errorDeviation), 3),
                    'high' => round($value + $band * $forecast->errorDeviation, 3),
                ];
            }

            unset($line['forecast'], $line['history']);

            return [
                ...$line,
                'model' => [
                    'method' => $forecast->method,
                    'parameters' => $forecast->parameters,
                    'candidates' => $forecast->candidates,
                    'mean_absolute_error' => $forecast->meanAbsoluteError,
                    'error_deviation' => $forecast->errorDeviation,
                    'bias' => $forecast->bias,
                    'zero_demand_share' => $forecast->zeroDemandShare,
                ],
                'past' => $past,
                'future' => $future,
            ];
        })->values());
    }

    /**
     * Run auto-reorder now for the branches in scope.
     */
    public function run(): JsonResponse
    {
        $this->requireInventoryManager();

        $company = $this->company();

        if (! $company->auto_reorder_enabled) {
            return response()->json(['message' => 'Auto-reorder is switched off for this company.', 'orders' => []], 422);
        }

        $orders = $this->autoReorder->run($company, $this->context()->branchIds);

        return response()->json([
            'message' => $orders->isEmpty()
                ? 'Nothing to order: every auto-reorder product is above its reorder point.'
                : sprintf('%d purchase order%s raised or updated.', $orders->count(), $orders->count() === 1 ? '' : 's'),
            'orders' => $this->summarise($orders),
        ]);
    }

    /**
     * Create draft purchase orders from lines picked in the planner.
     */
    public function createOrders(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $companyId = $this->companyId();

        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.branch_id' => ['required', 'integer', Rule::in($this->context()->accessibleBranchIds)],
            'lines.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'lines.*.supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
        ], [
            'lines.*.supplier_id.required' => 'Choose a supplier for every selected line.',
        ]);

        $orders = $this->autoReorder->createFromSelection($this->company(), $data['lines']);

        return response()->json([
            'message' => sprintf('%d draft purchase order%s created.', $orders->count(), $orders->count() === 1 ? '' : 's'),
            'orders' => $this->summarise($orders),
        ], 201);
    }

    /**
     * Switch auto-reorder on or off for several products, optionally setting their supplier.
     */
    public function toggleProducts(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $companyId = $this->companyId();

        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1'],
            'product_ids.*' => ['integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'enabled' => ['required', 'boolean'],
            'preferred_supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
        ]);

        $changes = ['auto_reorder' => $data['enabled']];

        if (! empty($data['preferred_supplier_id'])) {
            $changes['preferred_supplier_id'] = $data['preferred_supplier_id'];
        }

        $updated = Product::query()->forCompany($companyId)->whereIn('id', $data['product_ids'])->update($changes);

        $missingSupplier = $data['enabled']
            ? Product::query()->forCompany($companyId)->whereIn('id', $data['product_ids'])->whereNull('preferred_supplier_id')->count()
            : 0;

        return response()->json([
            'message' => sprintf('Auto-reorder %s for %d product%s.', $data['enabled'] ? 'switched on' : 'switched off', $updated, $updated === 1 ? '' : 's')
                .($missingSupplier > 0 ? " {$missingSupplier} still need a preferred supplier before they can be ordered." : ''),
            'missing_supplier' => $missingSupplier,
        ]);
    }

    public function settings(): JsonResponse
    {
        return response()->json($this->settingsPayload($this->company()));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->requireCompanyManager();

        $data = $request->validate([
            'auto_reorder_enabled' => ['required', 'boolean'],
            'reorder_service_level' => ['required', 'numeric', 'min:50', 'max:99.9'],
            'reorder_cover_days' => ['required', 'integer', 'min:1', 'max:365'],
            'auto_po_status' => ['required', Rule::in(['draft', 'ordered'])],
        ]);

        $company = $this->company();
        $company->update($data);

        return response()->json($this->settingsPayload($company));
    }

    private function company(): Company
    {
        return $this->context()->company;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(Company $company): array
    {
        return [
            'auto_reorder_enabled' => $company->auto_reorder_enabled,
            'reorder_service_level' => (float) $company->reorder_service_level,
            'reorder_cover_days' => (int) $company->reorder_cover_days,
            'auto_po_status' => $company->auto_po_status,
        ];
    }

    /**
     * @param  Collection<int, PurchaseOrder>  $orders
     * @return list<array<string, mixed>>
     */
    private function summarise(Collection $orders): array
    {
        return $orders->map(function (PurchaseOrder $order): array {
            $order->loadMissing(['supplier:id,name', 'branch:id,name']);

            return [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status,
                'source' => $order->source,
                'supplier' => $order->supplier?->name,
                'branch' => $order->branch?->name,
                'lines' => $order->items()->count(),
                'total' => $order->total,
            ];
        })->values()->all();
    }

    private function statusRank(string $status): int
    {
        return ['out' => 0, 'urgent' => 1, 'reorder' => 2, 'soon' => 3, 'ok' => 4][$status] ?? 5;
    }
}
