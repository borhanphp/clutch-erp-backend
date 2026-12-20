<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchStock;
use App\Models\StockMovement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class BranchController extends Controller
{
    /**
     * Every active branch of the selected company, for destination pickers.
     *
     * Users may send stock to branches they cannot otherwise open, so this
     * returns only the minimal fields needed to name a branch.
     */
    public function directory(): JsonResponse
    {
        $branches = Branch::query()
            ->where('company_id', $this->companyId())
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'company_id', 'name', 'code', 'type', 'city']);

        return response()->json(['data' => $branches]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser();

        $branches = Branch::query()
            ->whereIn('id', $user->accessibleBranchIds())
            ->when($request->filled('company_id'), fn ($query) => $query->where('company_id', $request->integer('company_id')))
            ->with(['company:id,name,code,color', 'manager:id,name'])
            ->withCount('users')
            ->orderBy('company_id')
            ->orderBy('name')
            ->get();

        $stats = BranchStock::query()
            ->whereIn('branch_id', $branches->pluck('id'))
            ->groupBy('branch_id')
            ->selectRaw('branch_id, SUM(quantity * avg_cost) as value, SUM(CASE WHEN quantity > 0 THEN 1 ELSE 0 END) as skus')
            ->get()
            ->keyBy('branch_id');

        return response()->json($branches->map(fn (Branch $branch): array => [
            ...$branch->toArray(),
            'stock_value' => round((float) ($stats[$branch->id]->value ?? 0), 2),
            'sku_count' => (int) ($stats[$branch->id]->skus ?? 0),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireCompanyManager();

        $data = $this->validated($request);
        abort_unless($this->currentUser()->canAccessCompany((int) $data['company_id']), 403);

        $branch = Branch::query()->create($data);

        return response()->json($branch->load('company:id,name,code,color'), 201);
    }

    public function show(Branch $branch): JsonResponse
    {
        abort_unless($this->currentUser()->canAccessBranch($branch->id), 403);

        return response()->json($branch->load(['company:id,name,code,color', 'manager:id,name', 'users:id,name,email,role']));
    }

    public function update(Request $request, Branch $branch): JsonResponse
    {
        $this->requireCompanyManager();
        abort_unless($this->currentUser()->canAccessBranch($branch->id), 403);

        $data = $this->validated($request, $branch);
        abort_unless($this->currentUser()->canAccessCompany((int) $data['company_id']), 403);

        $branch->update($data);

        return response()->json($branch->load('company:id,name,code,color'));
    }

    public function destroy(Branch $branch): JsonResponse
    {
        $this->requireCompanyManager();
        abort_unless($this->currentUser()->canAccessBranch($branch->id), 403);

        if (StockMovement::query()->where('branch_id', $branch->id)->exists()) {
            throw ValidationException::withMessages([
                'branch' => 'This branch has stock history and cannot be deleted. Deactivate it instead.',
            ]);
        }

        $branch->delete();

        return response()->json(['message' => 'Branch deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Branch $branch = null): array
    {
        $data = $request->validate([
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'name' => ['required', 'string', 'max:255'],
            'code' => [
                'required', 'string', 'max:12', 'alpha_dash',
                Rule::unique('branches', 'code')->where('company_id', $request->integer('company_id'))->ignore($branch?->id),
            ],
            'type' => ['required', Rule::in(['warehouse', 'store', 'office'])],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'manager_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('organization_id', $this->currentUser()->organization_id)],
            'is_active' => ['boolean'],
        ]);

        $data['code'] = strtoupper($data['code']);

        return $data;
    }
}
