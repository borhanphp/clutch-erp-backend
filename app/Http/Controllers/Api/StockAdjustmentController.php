<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockAdjustment;
use App\Services\StockAdjustmentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockAdjustmentController extends Controller
{
    public function __construct(private StockAdjustmentService $service) {}

    public function index(Request $request): JsonResponse
    {
        $adjustments = StockAdjustment::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds)
            ->with(['branch:id,name,code', 'creator:id,name'])
            ->withCount('items')
            ->when($request->filled('reason'), fn (Builder $query) => $query->where('reason', $request->string('reason')))
            ->when($request->filled('search'), fn (Builder $query) => $query->whereRaw('LOWER(number) LIKE ?', [$this->likeTerm($request->string('search'))]))
            ->latest('adjustment_date')
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        return response()->json($adjustments);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $companyId = $this->companyId();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'reason' => ['required', Rule::in(StockAdjustment::REASONS)],
            'adjustment_date' => ['required', 'date'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'distinct', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'not_in:0'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ]);

        $data['branch_id'] = $this->context()->writableBranchId($data['branch_id'] ?? null);

        $adjustment = $this->service->create($data, $companyId);

        return response()->json($this->present($adjustment), 201);
    }

    public function show(StockAdjustment $adjustment): JsonResponse
    {
        abort_unless($adjustment->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($adjustment->branch_id);

        return response()->json($this->present($adjustment));
    }

    private function present(StockAdjustment $adjustment): StockAdjustment
    {
        return $adjustment->load([
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,short_name',
            'branch:id,name,code',
            'creator:id,name',
        ]);
    }
}
