<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StockMovementController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', Rule::in(StockMovement::TYPES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $movements = StockMovement::query()
            ->forCompany($this->companyId())
            ->whereIn('branch_id', $this->context()->branchIds)
            ->with(['product:id,name,sku', 'branch:id,name,code', 'user:id,name'])
            ->when($request->filled('type'), fn (Builder $query) => $query->where('type', $request->string('type')))
            ->when($request->filled('product_id'), fn (Builder $query) => $query->where('product_id', $request->integer('product_id')))
            ->when($request->filled('date_from'), fn (Builder $query) => $query->where('created_at', '>=', $request->date('date_from')->startOfDay()))
            ->when($request->filled('date_to'), fn (Builder $query) => $query->where('created_at', '<=', $request->date('date_to')->endOfDay()))
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(function (Builder $q) use ($term): void {
                    $q->whereRaw('LOWER(reference_number) LIKE ?', [$term])
                        ->orWhereHas('product', fn (Builder $p) => $p->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(sku) LIKE ?', [$term]));
                });
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate($this->perPage($request, 25));

        return response()->json($movements);
    }
}
