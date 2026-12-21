<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\ServiceJob;
use App\Services\ServiceJobService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceJobController extends Controller
{
    public function __construct(private ServiceJobService $service) {}

    public function index(Request $request): JsonResponse
    {
        $base = ServiceJob::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds);

        $jobs = (clone $base)
            ->with(['branch:id,name,code'])
            ->when($request->filled('status'), fn (Builder $query) => $query->where('status', $request->string('status')))
            ->when($request->filled('customer_id'), fn (Builder $query) => $query->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(fn (Builder $q) => $q->whereRaw('LOWER(number) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(customer_name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(customer_phone) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(device_brand) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(device_model) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(imei_1) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(imei_2) LIKE ?', [$term]));
            })
            ->latest('received_date')
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        $counts = (clone $base)->groupBy('status')->selectRaw('status, COUNT(*) as total')->pluck('total', 'status');

        $monthStart = now()->startOfMonth();
        $summary = [
            'overdue' => (clone $base)->whereIn('status', ServiceJob::EDITABLE_STATUSES)
                ->whereNotNull('estimated_delivery_date')
                ->whereDate('estimated_delivery_date', '<', now()->toDateString())
                ->count(),
            'delivered_this_month' => (clone $base)->where('status', 'delivered')->where('delivered_at', '>=', $monthStart)->count(),
            'revenue_this_month' => round((float) (clone $base)->where('status', 'delivered')->where('delivered_at', '>=', $monthStart)->sum('total'), 2),
            'balance_outstanding' => round((float) (clone $base)->where('status', 'delivered')
                ->selectRaw('COALESCE(SUM(total - advance_paid - paid_on_delivery), 0) as owed')
                ->value('owed'), 2),
        ];

        return response()->json([...$jobs->toArray(), 'counts' => $counts, 'summary' => $summary]);
    }

    /**
     * Find the job a scanned code belongs to: the job number printed on the customer's slip and
     * the device tag, or failing that an IMEI — preferring a job that is still open.
     */
    public function scan(Request $request): JsonResponse
    {
        $code = trim((string) $request->validate(['code' => ['required', 'string', 'max:64']])['code']);

        $jobs = ServiceJob::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->accessibleBranchIds);

        $job = (clone $jobs)->whereRaw('UPPER(number) = ?', [mb_strtoupper($code)])->first()
            ?? (clone $jobs)
                ->where(fn (Builder $query) => $query->where('imei_1', $code)->orWhere('imei_2', $code))
                ->orderByRaw("CASE WHEN status IN ('received', 'in_progress', 'ready') THEN 0 ELSE 1 END")
                ->latest('id')
                ->first();

        abort_if($job === null, 404, "No service job matches {$code}.");

        return response()->json($this->present($job));
    }

    public function store(Request $request): JsonResponse
    {
        $job = $this->service->save(null, $this->validated($request), $this->companyId());

        return response()->json($this->present($job), 201);
    }

    public function show(ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);

        return response()->json($this->present($serviceJob));
    }

    public function update(Request $request, ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);

        return response()->json($this->present($this->service->save($serviceJob, $this->validated($request), $this->companyId())));
    }

    public function destroy(ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);
        $this->requireInventoryManager();
        abort_unless($serviceJob->status === 'received', 422, 'Only jobs that have not been started can be deleted.');

        $serviceJob->delete();

        return response()->json(['message' => 'Service job deleted.']);
    }

    public function start(ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);

        return response()->json($this->present($this->service->start($serviceJob)));
    }

    public function complete(ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);

        return response()->json($this->present($this->service->complete($serviceJob)));
    }

    public function deliver(Request $request, ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);

        $data = $request->validate([
            'payment' => ['required', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'method' => ['nullable', 'string', Rule::in(Payment::METHODS)],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $discount = isset($data['discount']) ? (float) $data['discount'] : null;

        return response()->json($this->present(
            $this->service->deliver($serviceJob, (float) $data['payment'], $discount, $data['method'] ?? 'cash', $data['reference'] ?? null),
        ));
    }

    public function cancel(ServiceJob $serviceJob): JsonResponse
    {
        $this->ensureAccessible($serviceJob);
        $this->requireInventoryManager();

        return response()->json($this->present($this->service->cancel($serviceJob)));
    }

    private function ensureAccessible(ServiceJob $job): void
    {
        abort_unless($job->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($job->branch_id);
    }

    private function present(ServiceJob $job): ServiceJob
    {
        return $job->load([
            'items.product:id,name,sku,unit_id',
            'items.product.unit:id,short_name',
            'customer:id,name,phone',
            'branch:id,name,code,phone,email,address,city',
            'company:id,name,legal_name,phone,email,address,logo_path',
            'creator:id,name',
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
            'received_date' => ['required', 'date'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_phone' => ['required', 'string', 'max:40'],
            'device_brand' => ['required', 'string', 'max:80'],
            'device_model' => ['nullable', 'string', 'max:120'],
            'imei_1' => ['nullable', 'string', 'max:32'],
            'imei_2' => ['nullable', 'string', 'max:32'],
            'accessories' => ['nullable', 'array'],
            'accessories.*' => ['string', Rule::in(ServiceJob::ACCESSORIES)],
            'accessories_note' => ['nullable', 'string', 'max:255'],
            'problem' => ['required', 'string', 'max:5000'],
            'condition_notes' => ['nullable', 'string', 'max:5000'],
            'estimated_delivery_date' => ['nullable', 'date', 'after_or_equal:received_date'],
            'estimated_cost' => ['nullable', 'numeric', 'min:0'],
            'advance_paid' => ['nullable', 'numeric', 'min:0'],
            'work_done' => ['nullable', 'string', 'max:5000'],
            'service_charge' => ['nullable', 'numeric', 'min:0'],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['nullable', 'array'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        $data['branch_id'] = $this->context()->writableBranchId($data['branch_id'] ?? null);
        $data['customer_name'] = trim($data['customer_name']);
        $data['customer_phone'] = trim($data['customer_phone']);

        return $data;
    }
}
