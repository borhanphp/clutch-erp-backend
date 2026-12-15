<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\Company;
use App\Support\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveTenantContext
{
    public function __construct(private TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $companyIds = $user->accessibleCompanyIds();

        abort_if($companyIds === [], 403, 'Your account is not assigned to any company.');

        $companyId = (int) ($request->header('X-Company-Id') ?: $companyIds[0]);

        abort_unless(in_array($companyId, $companyIds, true), 403, 'You do not have access to this company.');

        $this->context->company = Company::query()->findOrFail($companyId);
        $this->context->accessibleBranchIds = $user->accessibleBranchIds($companyId);
        $this->context->branchIds = $this->context->accessibleBranchIds;

        $branchId = $request->header('X-Branch-Id');

        if ($branchId !== null && $branchId !== '' && $branchId !== 'all') {
            $branchId = (int) $branchId;
            abort_unless(in_array($branchId, $this->context->accessibleBranchIds, true), 403, 'You do not have access to this branch.');
            $this->context->branch = Branch::query()->findOrFail($branchId);
            $this->context->branchIds = [$branchId];
        }

        return $next($request);
    }
}
