<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockTransferController extends Controller
{
    public function __construct(private StockTransferService $service) {}

    public function index(Request $request): JsonResponse
    {
        $branchIds = $this->context()->branchIds;

        $base = StockTransfer::query()
            ->forCompany($this->companyId())
            ->where(fn (Builder $query) => $query->whereIn('from_branch_id', $branchIds)->orWhereIn('to_branch_id', $branchIds));

        $transfers = (clone $base)
            ->with(['fromBranch:id,name,code', 'toBranch:id,name,code', 'creator:id,name'])
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->string('direction')->toString() === 'outgoing', fn (Builder $query) => $query->whereIn('from_branch_id', $branchIds))
            ->when($request->string('direction')->toString() === 'incoming', fn (Builder $query) => $query->whereIn('to_branch_id', $branchIds))
            ->when($request->filled('search'), fn (Builder $query) => $query->whereRaw('LOWER(number) LIKE ?', [$this->likeTerm($request->string('search'))]))
            ->latest('transfer_date')
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        $counts = (clone $base)->groupBy('status')->selectRaw('status, COUNT(*) as total')->pluck('total', 'status');

        return response()->json([...$transfers->toArray(), 'counts' => $counts]);
    }

    public function store(Request $request): JsonResponse
    {
        $transfer = $this->service->save(null, $this->validated($request), $this->companyId());

        return response()->json($this->present($transfer), 201);
    }

    public function show(StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);

        return response()->json($this->present($transfer));
    }

    public function update(Request $request, StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);
        $this->context()->ensureBranchAccessible($transfer->from_branch_id);

        return response()->json($this->present($this->service->save($transfer, $this->validated($request), $this->companyId())));
    }

    public function destroy(StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);
        $this->context()->ensureBranchAccessible($transfer->from_branch_id);
        abort_unless($transfer->status === 'draft', 422, 'Only drafts can be deleted.');

        $transfer->delete();

        return response()->json(['message' => 'Transfer deleted.']);
    }

    public function dispatch(StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);
        $this->context()->ensureBranchAccessible($transfer->from_branch_id);

        return response()->json($this->present($this->service->dispatch($transfer)));
    }

    public function receive(StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);
        $this->context()->ensureBranchAccessible($transfer->to_branch_id);

        return response()->json($this->present($this->service->receive($transfer)));
    }

    public function cancel(StockTransfer $transfer): JsonResponse
    {
        $this->ensureVisible($transfer);
        $this->context()->ensureBranchAccessible($transfer->from_branch_id);
        $this->requireInventoryManager();

        return response()->json($this->present($this->service->cancel($transfer)));
    }

    private function ensureVisible(StockTransfer $transfer): void
    {
        abort_unless($transfer->company_id === $this->companyId(), 404);

        $accessible = $this->context()->accessibleBranchIds;
        abort_unless(
            in_array($transfer->from_branch_id, $accessible, true) || in_array($transfer->to_branch_id, $accessible, true),
            403,
        );
    }

    private function present(StockTransfer $transfer): StockTransfer
    {
        return $transfer->load([
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,short_name',
            'fromBranch:id,name,code,address,city',
            'toBranch:id,name,code,address,city',
            'creator:id,name',
            'receiver:id,name',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request): array
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'from_branch_id' => ['nullable', 'integer'],
            'to_branch_id' => ['required', 'integer', Rule::exists('branches', 'id')->where('company_id', $companyId)],
            'transfer_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $data['from_branch_id'] = $this->context()->writableBranchId($data['from_branch_id'] ?? null, 'from_branch_id');

        return $data;
    }
}
