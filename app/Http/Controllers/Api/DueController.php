<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\ServiceJob;
use App\Models\SupplierPayment;
use App\Services\AccountBook;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who owes the business money (customers, on fulfilled sales and delivered repairs) and whom
 * it owes (suppliers, on purchase orders), and settling either.
 */
class DueController extends Controller
{
    private const LIMIT = 500;

    public function __construct(private PaymentService $payments, private AccountBook $book) {}

    public function receivables(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $term = $request->filled('search') ? $this->likeTerm((string) $request->string('search')) : null;

        $sales = SalesOrder::query()
            ->where('sales_orders.company_id', $this->companyId())
            ->whereIn('sales_orders.branch_id', $this->context()->branchIds)
            ->where('sales_orders.status', 'fulfilled')
            ->whereRaw('sales_orders.total - sales_orders.paid_total > 0.004')
            ->leftJoin('customers', 'customers.id', '=', 'sales_orders.customer_id')
            ->join('branches', 'branches.id', '=', 'sales_orders.branch_id')
            ->when($term, fn ($q) => $q->where(fn ($q) => $q->whereRaw('LOWER(sales_orders.number) LIKE ?', [$term])->orWhereRaw('LOWER(customers.name) LIKE ?', [$term])->orWhereRaw('LOWER(customers.phone) LIKE ?', [$term])))
            ->orderBy('sales_orders.fulfilled_at')
            ->limit(self::LIMIT)
            ->get(['sales_orders.id', 'sales_orders.number', 'sales_orders.fulfilled_at as billed_at', 'sales_orders.total', 'sales_orders.paid_total as paid', 'sales_orders.customer_id', 'customers.name as customer_name', 'customers.phone as customer_phone', 'branches.name as branch_name'])
            ->map(fn (SalesOrder $order): array => $this->receivable('sales_order', $order));

        $repairs = ServiceJob::query()
            ->where('service_jobs.company_id', $this->companyId())
            ->whereIn('service_jobs.branch_id', $this->context()->branchIds)
            ->where('service_jobs.status', 'delivered')
            ->whereRaw('service_jobs.total - service_jobs.advance_paid - service_jobs.paid_on_delivery - service_jobs.paid_later > 0.004')
            ->join('branches', 'branches.id', '=', 'service_jobs.branch_id')
            ->when($term, fn ($q) => $q->where(fn ($q) => $q->whereRaw('LOWER(service_jobs.number) LIKE ?', [$term])->orWhereRaw('LOWER(service_jobs.customer_name) LIKE ?', [$term])->orWhereRaw('LOWER(service_jobs.customer_phone) LIKE ?', [$term])))
            ->orderBy('service_jobs.delivered_at')
            ->limit(self::LIMIT)
            ->get(['service_jobs.id', 'service_jobs.number', 'service_jobs.delivered_at as billed_at', 'service_jobs.total', 'service_jobs.customer_id', 'service_jobs.customer_name', 'service_jobs.customer_phone', 'branches.name as branch_name',
                DB::raw('service_jobs.advance_paid + service_jobs.paid_on_delivery + service_jobs.paid_later as paid')])
            ->map(fn (ServiceJob $job): array => $this->receivable('service_job', $job));

        $rows = $sales->concat($repairs)->sortBy('billed_at')->values();

        return response()->json([
            'rows' => $rows,
            'total' => round($rows->sum('due'), 2),
            'by_customer' => $this->group($rows, 'customer_name'),
        ]);
    }

    /**
     * Take a payment towards what a customer owes on a sale or a repair.
     */
    public function collect(Request $request, string $type, int $id): JsonResponse
    {
        $this->requireInventoryManager();

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'method' => ['required', Rule::in(Payment::METHODS)],
            'money_account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $payable = match ($type) {
            'sales_order' => SalesOrder::query()->where('company_id', $this->companyId())->findOrFail($id),
            'service_job' => ServiceJob::query()->where('company_id', $this->companyId())->findOrFail($id),
            default => abort(404),
        };
        $this->context()->ensureBranchAccessible($payable->branch_id);

        $payment = $this->payments->collectDue($payable, [...$data, 'amount' => (float) $data['amount']]);

        return response()->json($payment->load('account:id,name'), 201);
    }

    public function payables(Request $request): JsonResponse
    {
        $this->requireInventoryManager();
        $term = $request->filled('search') ? $this->likeTerm((string) $request->string('search')) : null;

        $rows = PurchaseOrder::query()
            ->where('purchase_orders.company_id', $this->companyId())
            ->whereIn('purchase_orders.branch_id', $this->context()->branchIds)
            ->whereIn('purchase_orders.status', ['ordered', 'partial', 'received'])
            ->whereRaw('purchase_orders.total - purchase_orders.paid_total > 0.004')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->join('branches', 'branches.id', '=', 'purchase_orders.branch_id')
            ->when($term, fn ($q) => $q->where(fn ($q) => $q->whereRaw('LOWER(purchase_orders.number) LIKE ?', [$term])->orWhereRaw('LOWER(suppliers.name) LIKE ?', [$term])->orWhereRaw('LOWER(purchase_orders.supplier_reference) LIKE ?', [$term])))
            ->orderBy('purchase_orders.order_date')
            ->orderBy('purchase_orders.id')
            ->limit(self::LIMIT)
            ->get(['purchase_orders.id', 'purchase_orders.number', 'purchase_orders.status', 'purchase_orders.order_date', 'purchase_orders.supplier_reference', 'purchase_orders.total', 'purchase_orders.paid_total', 'purchase_orders.supplier_id', 'suppliers.name as supplier_name', 'branches.name as branch_name'])
            ->map(fn (PurchaseOrder $order): array => [
                ...$order->only(['id', 'number', 'status', 'supplier_reference', 'supplier_id', 'supplier_name', 'branch_name']),
                'order_date' => $order->order_date instanceof \DateTimeInterface ? $order->order_date->format('Y-m-d') : (string) $order->order_date,
                'total' => $order->total,
                'paid' => $order->paid_total,
                'due' => round($order->total - $order->paid_total, 2),
            ]);

        return response()->json([
            'rows' => $rows,
            'total' => round($rows->sum('due'), 2),
            'by_supplier' => $this->group($rows, 'supplier_name'),
        ]);
    }

    /**
     * Pay a supplier towards a purchase order, from one of the money accounts.
     */
    public function pay(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->requireInventoryManager();
        abort_unless($purchaseOrder->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($purchaseOrder->branch_id);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'money_account_id' => ['required', 'integer'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['money_account_id.required' => 'Choose the account the money was paid from.']);

        $account = $this->book->account($this->companyId(), (int) $data['money_account_id']);

        $payment = DB::transaction(function () use ($purchaseOrder, $data, $account): SupplierPayment {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($purchaseOrder->id);
            $amount = round((float) $data['amount'], 2);

            if (! in_array($order->status, ['ordered', 'partial', 'received'], true)) {
                throw ValidationException::withMessages(['amount' => 'Only ordered or received purchase orders can be paid.']);
            }
            if ($amount > round($order->total - $order->paid_total, 2)) {
                throw ValidationException::withMessages(['amount' => sprintf('The amount is more than the %s still owed.', number_format($order->total - $order->paid_total, 2))]);
            }

            $payment = SupplierPayment::query()->create([
                ...$data,
                'amount' => $amount,
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'supplier_id' => $order->supplier_id,
                'purchase_order_id' => $order->id,
                'created_by' => $this->currentUser()->id,
            ]);
            $order->update(['paid_total' => round($order->paid_total + $amount, 2)]);

            $this->book->post($account, 'supplier_payment', -$amount, $data['paid_on'], "Paid {$order->supplier->name} for {$order->number}", $payment, $order->branch_id);

            return $payment;
        });

        return response()->json($payment->load('account:id,name'), 201);
    }

    /**
     * Undo a supplier payment entered by mistake.
     */
    public function destroySupplierPayment(SupplierPayment $supplierPayment): JsonResponse
    {
        $this->requireInventoryManager();
        abort_unless($supplierPayment->company_id === $this->companyId(), 404);
        $this->context()->ensureBranchAccessible($supplierPayment->branch_id);

        DB::transaction(function () use ($supplierPayment): void {
            $order = PurchaseOrder::query()->lockForUpdate()->findOrFail($supplierPayment->purchase_order_id);
            $order->update(['paid_total' => max(0, round($order->paid_total - $supplierPayment->amount, 2))]);
            $this->book->remove($supplierPayment);
            $supplierPayment->delete();
        });

        return response()->json(['message' => 'Payment removed.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function receivable(string $type, SalesOrder|ServiceJob $document): array
    {
        $billedAt = $document->getAttribute('billed_at');
        $paid = round((float) $document->getAttribute('paid'), 2);

        return [
            'type' => $type,
            'id' => $document->id,
            'number' => $document->number,
            'billed_at' => $billedAt ? substr((string) $billedAt, 0, 10) : null,
            'customer_id' => $document->customer_id,
            'customer_name' => $document->getAttribute('customer_name') ?? 'Walk-in',
            'customer_phone' => $document->getAttribute('customer_phone'),
            'branch_name' => $document->getAttribute('branch_name'),
            'total' => (float) $document->total,
            'paid' => $paid,
            'due' => round((float) $document->total - $paid, 2),
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array{name: string, count: int, due: float}>
     */
    private function group(Collection $rows, string $key): array
    {
        return $rows->groupBy($key)
            ->map(fn (Collection $group, string $name): array => ['name' => $name, 'count' => $group->count(), 'due' => round($group->sum('due'), 2)])
            ->sortByDesc('due')
            ->values()
            ->all();
    }
}
