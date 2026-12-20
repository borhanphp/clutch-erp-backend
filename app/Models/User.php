<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\MediaStorage;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable(['organization_id', 'name', 'email', 'password', 'role', 'phone', 'job_title', 'is_active', 'last_login_at'])]
#[Hidden(['password', 'remember_token', 'avatar_path'])]
#[Appends(['avatar_url'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /** @var array<int, list<int>> */
    private array $branchIdCache = [];

    /** @var list<int>|null */
    private ?array $companyIdCache = null;

    protected static function booted(): void
    {
        static::deleted(fn (User $user) => MediaStorage::delete($user->avatar_path));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * Public address of the profile picture, or null when the user has none.
     *
     * @return Attribute<string|null, never>
     */
    protected function avatarUrl(): Attribute
    {
        return Attribute::get(fn (): ?string => MediaStorage::url($this->attributes['avatar_path'] ?? null));
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class);
    }

    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === Role::SuperAdmin;
    }

    public function isCompanyAdmin(): bool
    {
        return $this->role === Role::CompanyAdmin;
    }

    public function canManageCompanies(): bool
    {
        return in_array($this->role, [Role::SuperAdmin, Role::CompanyAdmin], true);
    }

    /**
     * Managers and above may adjust stock, approve orders and edit the catalog.
     */
    public function canManageInventory(): bool
    {
        return $this->role !== Role::Staff;
    }

    /**
     * @return list<int>
     */
    public function accessibleCompanyIds(): array
    {
        if ($this->companyIdCache !== null) {
            return $this->companyIdCache;
        }

        $companies = Company::query()->where('organization_id', $this->organization_id);

        // A super admin runs their own organization, never anyone else's.
        if (! $this->isSuperAdmin()) {
            $companies->whereIn('id', $this->isCompanyAdmin()
                ? $this->companies()->pluck('companies.id')
                : $this->branches()->distinct()->pluck('branches.company_id'));
        }

        // Same order as the context endpoint, so a request without X-Company-Id
        // falls back to the company the app shows first.
        $ids = $companies->orderBy('name')->pluck('id');

        return $this->companyIdCache = $ids->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * @return list<int>
     */
    public function accessibleBranchIds(?int $companyId = null): array
    {
        $key = $companyId ?? 0;

        if (isset($this->branchIdCache[$key])) {
            return $this->branchIdCache[$key];
        }

        $query = Branch::query()->whereIn('company_id', $this->accessibleCompanyIds());

        if (! $this->canManageCompanies()) {
            $query->whereIn('id', $this->branches()->pluck('branches.id'));
        }

        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }

        return $this->branchIdCache[$key] = $query->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function canAccessCompany(int $companyId): bool
    {
        return in_array($companyId, $this->accessibleCompanyIds(), true);
    }

    public function canAccessBranch(int $branchId): bool
    {
        return in_array($branchId, $this->accessibleBranchIds(), true);
    }

    public function flushAccessCache(): void
    {
        $this->companyIdCache = null;
        $this->branchIdCache = [];
    }
}
