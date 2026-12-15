<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Services\PurchaseOrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PurchaseOrderController extends Controller
{
    public function __construct(private PurchaseOrderService $service) {}

    public function index(Request $request): JsonResponse
    {
        $base = PurchaseOrder::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds);

        $orders = (clone $base)
            ->with(['supplier:id,name', 'branch:id,name,code'])
            ->withCount('items')
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('supplier_id'), fn (Builder $query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(fn (Builder $q) => $q->whereRaw('LOWER(number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(supplier_reference) LIKE ?', [$term])
                    ->orWhereHas('supplier', fn (Builder $s) => $s->whereRaw('LOWER(name) LIKE ?', [$term])));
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

    public function show(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);

        return response()->json($this->present($purchaseOrder));
    }

    public function update(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);

        $order = $this->service->save($purchaseOrder, $this->validated($request), $this->companyId());

        return response()->json($this->present($order));
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);
        abort_unless($purchaseOrder->status === 'draft', 422, 'Only drafts can be deleted.');

        $purchaseOrder->delete();

        return response()->json(['message' => 'Purchase order deleted.']);
    }

    public function order(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);
        $this->requireInventoryManager();

        return response()->json($this->present($this->service->markOrdered($purchaseOrder)));
    }

    public function receive(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);

        $data = $request->validate([
            'all' => ['boolean'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['array', 'required_unless:all,true'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'min:0'],
        ]);

        $order = ($data['all'] ?? false)
            ? $this->service->receiveAll($purchaseOrder, $data['note'] ?? null)
            : $this->service->receive(
                $purchaseOrder,
                collect($data['items'])->pluck('quantity', 'id')->map(fn ($quantity): float => (float) $quantity)->all(),
                $data['note'] ?? null,
            );

        return response()->json($this->present($order));
    }

    public function cancel(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->ensureAccessible($purchaseOrder);
        $this->requireInventoryManager();

        return response()->json($this->present($this->service->cancel($purchaseOrder)));
    }

    private function ensureAccessible(PurchaseOrder $order): void
    {
        abort_unless($order->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($order->branch_id);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PurchaseOrder $order): array
    {
        $order->load([
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,short_name',
            'supplier:id,name,email,phone,address,city,payment_terms',
            'branch:id,name,code,address,city',
            'creator:id,name',
        ]);

        return [
            ...$order->toArray(),
            'receipts' => StockMovement::query()
                ->where('reference_type', $order->getMorphClass())
                ->where('reference_id', $order->id)
                ->with(['product:id,name,sku', 'user:id,name'])
                ->latest('created_at')
                ->get(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'supplier_id' => ['required', 'integer', Rule::exists('suppliers', 'id')->where('company_id', $companyId)],
            'order_date' => ['required', 'date'],
            'expected_date' => ['nullable', 'date', 'after_or_equal:order_date'],
            'supplier_reference' => ['nullable', 'string', 'max:255'],
            'shipping' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $data['branch_id'] = $this->context()->writableBranchId($data['branch_id'] ?? null);

        return $data;
    }
}
