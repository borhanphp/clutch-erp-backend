<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BranchStock;
use App\Models\Company;
use App\Models\StockMovement;
use App\Support\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CompanyController extends Controller
{
    public function index(): JsonResponse
    {
        $companies = Company::query()
            ->whereIn('id', $this->currentUser()->accessibleCompanyIds())
            ->withCount(['branches', 'products', 'users'])
            ->orderBy('name')
            ->get();

        $values = BranchStock::query()
            ->join('branches', 'branches.id', '=', 'branch_stocks.branch_id')
            ->whereIn('branches.company_id', $companies->pluck('id'))
            ->groupBy('branches.company_id')
            ->selectRaw('branches.company_id, SUM(branch_stocks.quantity * branch_stocks.avg_cost) as value')
            ->pluck('value', 'company_id');

        return response()->json($companies->map(fn (Company $company): array => [
            ...$company->toArray(),
            'stock_value' => round((float) ($values[$company->id] ?? 0), 2),
        ]));
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireSuperAdmin();

        $company = Company::query()->create([
            ...$this->validated($request),
            'organization_id' => $this->currentUser()->organization_id,
        ]);

        return response()->json($company, 201);
    }

    public function show(Company $company): JsonResponse
    {
        abort_unless($this->currentUser()->canAccessCompany($company->id), 403);

        return response()->json($company->loadCount(['branches', 'products', 'users'])->load('branches'));
    }

    public function update(Request $request, Company $company): JsonResponse
    {
        $this->requireCompanyManager();
        abort_unless($this->currentUser()->canAccessCompany($company->id), 403);

        $company->update($this->validated($request, $company));

        return response()->json($company);
    }

    /**
     * Upload or replace the company logo shown in the app and on printed documents.
     */
    public function uploadLogo(Request $request, Company $company): JsonResponse
    {
        $this->requireCompanyManager();
        abort_unless($this->currentUser()->canAccessCompany($company->id), 403);

        $request->validate(['logo' => MediaStorage::imageRules()]);

        $company->forceFill([
            'logo_path' => MediaStorage::replace($request->file('logo'), "companies/{$company->id}", $company->logo_path),
        ])->save();

        return response()->json($company);
    }

    public function removeLogo(Company $company): JsonResponse
    {
        $this->requireCompanyManager();
        abort_unless($this->currentUser()->canAccessCompany($company->id), 403);

        MediaStorage::delete($company->logo_path);
        $company->forceFill(['logo_path' => null])->save();

        return response()->json($company);
    }

    public function destroy(Company $company): JsonResponse
    {
        $this->requireSuperAdmin();

        if (StockMovement::query()->where('company_id', $company->id)->exists()) {
            throw ValidationException::withMessages([
                'company' => 'This company has inventory history and cannot be deleted. Deactivate it instead.',
            ]);
        }

        $company->delete();

        return response()->json(['message' => 'Company deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?Company $company = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:12', 'alpha_dash', Rule::unique('companies', 'code')->where('organization_id', $this->currentUser()->organization_id)->ignore($company?->id)],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:255'],
            'currency' => ['nullable', 'string', 'size:3'],
            'color' => ['nullable', 'string', 'max:16'],
            'is_active' => ['boolean'],
        ]);

        $data['code'] = strtoupper($data['code']);

        if (! empty($data['currency'])) {
            $data['currency'] = strtoupper($data['currency']);
        }

        return $data;
    }
}
