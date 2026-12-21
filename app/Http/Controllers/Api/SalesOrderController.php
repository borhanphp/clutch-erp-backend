<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SalesOrder;
use App\Services\SalesOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SalesOrderController extends Controller
{
    public function __construct(private SalesOrderService $service) {}

    public function index(Request $request): JsonResponse
    {
        $base = SalesOrder::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds);

        $orders = (clone $base)
            ->with(['customer:id,name', 'branch:id,name,code'])
            ->withCount('items')
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('customer_id'), fn (Builder $query) => $query->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('channel'), fn (Builder $query) => $query->where('channel', $request->string('channel')))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(fn (Builder $q) => $q->whereRaw('LOWER(number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(customer_reference) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(shipping_name) LIKE ?', [$term])
                    ->orWhereRaw('shipping_phone LIKE ?', [$term])
                    ->orWhereHas('customer', fn (Builder $c) => $c->whereRaw('LOWER(name) LIKE ?', [$term])));
            })
            ->latest('order_date')
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        $counts = (clone $base)->groupBy('status')->selectRaw('status, COUNT(*) as total')->pluck('total', 'status');

        return response()->json([...$orders->toArray(), 'counts' => $counts]);
    }

    public function store(Request $request): JsonResponse
    {
        $order = $this->service->save(null, $this->validated($request), $this->companyId());

        return response()->json($this->present($order), 201);
    }

    public function show(SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);

        return response()->json($this->present($salesOrder));
    }

    public function update(Request $request, SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);

        return response()->json($this->present($this->service->save($salesOrder, $this->validated($request), $this->companyId())));
    }

    public function destroy(SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);
        abort_unless($salesOrder->status === 'draft', 422, 'Only drafts can be deleted.');

        $salesOrder->delete();

        return response()->json(['message' => 'Sales order deleted.']);
    }

    public function confirm(SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);

        return response()->json($this->present($this->service->confirm($salesOrder)));
    }

    public function fulfil(Request $request, SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);
        $note = $request->validate(['note' => ['nullable', 'string', 'max:255']])['note'] ?? null;

        return response()->json($this->present($this->service->fulfil($salesOrder, $note)));
    }

    public function cancel(SalesOrder $salesOrder): JsonResponse
    {
        $this->ensureAccessible($salesOrder);
        $this->requireInventoryManager();

        return response()->json($this->present($this->service->cancel($salesOrder)));
    }

    private function ensureAccessible(SalesOrder $order): void
    {
        abort_unless($order->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($order->branch_id);
    }

    private function present(SalesOrder $order): SalesOrder
    {
        return $order->load([
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,short_name',
            'customer:id,name,email,phone,address,city,payment_terms',
            'branch:id,name,code,address,city',
            'creator:id,name',
            'company:id,name,legal_name,phone,email,address,tax_number,logo_path',
            'payments:id,payable_type,payable_id,method,amount,reference,paid_at',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'order_date' => ['required', 'date'],
            'customer_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $data['branch_id'] = $this->context()->writableBranchId($data['branch_id'] ?? null);

        return $data;
    }
}
