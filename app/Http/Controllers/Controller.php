<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\User;
use App\Support\TenantContext;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function context(): TenantContext
    {
        return app(TenantContext::class);
    }

    protected function currentUser(): User
    {
        return request()->user();
    }

    /**
     * The organization the signed-in user belongs to; everything they see lives inside it.
     */
    protected function organization(): Organization
    {
        return $this->currentUser()->organization;
    }

    protected function companyId(): int
    {
        return $this->context()->companyId();
    }

    protected function requireInventoryManager(): void
    {
        abort_unless($this->currentUser()->canManageInventory(), 403, 'Your role does not allow this action.');
    }

    protected function requireCompanyManager(): void
    {
        abort_unless($this->currentUser()->canManageCompanies(), 403, 'Only administrators can perform this action.');
    }

    protected function requireSuperAdmin(): void
    {
        abort_unless($this->currentUser()->isSuperAdmin(), 403, 'Only super administrators can perform this action.');
    }

    protected function perPage(Request $request, int $default = 15): int
    {
        return max(1, min(100, $request->integer('per_page', $default)));
    }

    /**
     * Escape a search term for use inside a LIKE pattern.
     */
    protected function likeTerm(string $term): string
    {
        return '%'.mb_strtolower(addcslashes($term, '%_\\')).'%';
    }
}
