<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\PosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PosController extends Controller
{
    public function __construct(private PosService $service) {}

    /**
     * Ring up a sale at the till: stock leaves the branch and the payments are recorded.
     */
    public function store(Request $request): JsonResponse
    {
        $companyId = $this->companyId();

        $data = $request->validate([
            'branch_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('company_id', $companyId)],
            'discount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->where('company_id', $companyId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'payments' => ['nullable', 'array', 'max:10'],
            'payments.*.method' => ['required', 'string', Rule::in(Payment::METHODS)],
            'payments.*.amount' => ['required', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
        ], [
            'items.required' => 'Scan or add at least one product.',
        ]);

        $data['branch_id'] = $this->context()->writableBranchId($data['branch_id'] ?? null);

        $order = $this->service->sell($data, $companyId);

        return response()->json($order->load([
            'items.product:id,name,sku,barcode,unit_id',
            'items.product.unit:id,short_name',
            'customer:id,name,phone',
            'branch:id,name,code,phone,email,address,city',
            'company:id,name,legal_name,phone,email,address,tax_number,logo_path',
            'creator:id,name',
            'payments:id,payable_type,payable_id,method,amount,reference,paid_at',
        ]), 201);
    }
}
