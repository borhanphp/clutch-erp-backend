<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;

class ContextController extends Controller
{
    /**
     * The organization plus every company and branch the user can switch to.
     */
    public function __invoke(): JsonResponse
    {
        $user = $this->currentUser();
        $branchIds = $user->accessibleBranchIds();

        $companies = Company::query()
            ->whereIn('id', $user->accessibleCompanyIds())
            ->orderBy('name')
            ->with(['branches' => fn ($query) => $query->whereIn('id', $branchIds)->orderBy('name')])
            ->get(['id', 'name', 'code', 'color', 'logo_path', 'currency', 'is_active']);

        return response()->json([
            'organization' => Organization::current(),
            'companies' => $companies,
        ]);
    }
}
