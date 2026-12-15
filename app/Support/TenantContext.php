<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Validation\ValidationException;

/**
 * The company and branch scope of the current API request.
 *
 * Resolved by the ResolveTenantContext middleware from the X-Company-Id and
 * X-Branch-Id headers, after checking them against the user's access.
 */
class TenantContext
{
    public ?Company $company = null;

    public ?Branch $branch = null;

    /** @var list<int> Branches in scope: the selected branch, or every branch of the company the user may access. */
    public array $branchIds = [];

    /** @var list<int> Every branch of the company the user may access, regardless of the selected branch. */
    public array $accessibleBranchIds = [];

    public function companyId(): int
    {
        return (int) $this->company?->id;
    }

    public function hasBranch(): bool
    {
        return $this->branch !== null;
    }

    /**
     * Resolve the branch a document is written to: an explicit id from the request,
     * falling back to the selected branch. The branch must be accessible.
     */
    public function writableBranchId(?int $branchId, string $field = 'branch_id'): int
    {
        $branchId ??= $this->branch?->id;

        if ($branchId === null) {
            throw ValidationException::withMessages([$field => 'Select a branch.']);
        }

        if (! in_array((int) $branchId, $this->accessibleBranchIds, true)) {
            throw ValidationException::withMessages([$field => 'You do not have access to this branch.']);
        }

        return (int) $branchId;
    }

    public function ensureBranchAccessible(int $branchId): void
    {
        abort_unless(in_array($branchId, $this->accessibleBranchIds, true), 403, 'You do not have access to this branch.');
    }
}
