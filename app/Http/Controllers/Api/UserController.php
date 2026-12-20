<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Support\MediaStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireCompanyManager();

        $users = $this->visibleUsers()
            ->with(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id'])
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(fn (Builder $q) => $q->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term]));
            })
            ->when($request->filled('role'), fn (Builder $query) => $query->where('role', $request->string('role')))
            ->orderBy('name')
            ->paginate($this->perPage($request, 20));

        return response()->json($users);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireCompanyManager();

        $data = $this->validated($request);

        $user = DB::transaction(function () use ($data): User {
            $user = User::query()->create([
                ...collect($data)->except(['company_ids', 'branch_ids'])->all(),
                'organization_id' => $this->currentUser()->organization_id,
                'email' => mb_strtolower($data['email']),
            ]);
            $this->syncAccess($user, $data);

            return $user;
        });

        return response()->json($user->load(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id']), 201);
    }

    public function show(User $user): JsonResponse
    {
        $this->requireCompanyManager();
        $this->ensureVisible($user);

        return response()->json($user->load(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id']));
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $this->requireCompanyManager();
        $this->ensureVisible($user);

        $data = $this->validated($request, $user);

        if ($user->is($this->currentUser()) && ($data['role'] !== $user->role->value || ! ($data['is_active'] ?? true))) {
            throw ValidationException::withMessages(['role' => 'You cannot change your own role or deactivate yourself.']);
        }

        DB::transaction(function () use ($user, $data): void {
            $attributes = collect($data)->except(['company_ids', 'branch_ids', 'password'])->all();
            $attributes['email'] = mb_strtolower($data['email']);

            if (! empty($data['password'])) {
                $attributes['password'] = $data['password'];
            }

            $user->update($attributes);
            $this->syncAccess($user, $data);
        });

        return response()->json($user->load(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id']));
    }

    /**
     * Set another user's profile picture; anyone may change their own from their profile.
     */
    public function uploadAvatar(Request $request, User $user): JsonResponse
    {
        $this->requireCompanyManager();
        $this->ensureVisible($user);

        $request->validate(['avatar' => MediaStorage::imageRules()]);

        $user->forceFill([
            'avatar_path' => MediaStorage::replace($request->file('avatar'), "avatars/{$user->id}", $user->avatar_path),
        ])->save();

        return response()->json($user->load(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id']));
    }

    public function removeAvatar(User $user): JsonResponse
    {
        $this->requireCompanyManager();
        $this->ensureVisible($user);

        MediaStorage::delete($user->avatar_path);
        $user->forceFill(['avatar_path' => null])->save();

        return response()->json($user->load(['companies:id,name,code,color,logo_path', 'branches:id,name,code,company_id']));
    }

    public function destroy(User $user): JsonResponse
    {
        $this->requireCompanyManager();
        $this->ensureVisible($user);

        if ($user->is($this->currentUser())) {
            throw ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json(['message' => 'User deleted.']);
    }

    /**
     * Users a company admin may see: anyone attached to one of their companies or its branches.
     */
    private function visibleUsers(): Builder
    {
        $actor = $this->currentUser();

        if ($actor->isSuperAdmin()) {
            return User::query()->where('organization_id', $actor->organization_id);
        }

        $companyIds = $actor->accessibleCompanyIds();

        return User::query()
            ->where('organization_id', $actor->organization_id)
            ->where('role', '!=', Role::SuperAdmin->value)
            ->where(function (Builder $query) use ($companyIds): void {
                $query->whereHas('companies', fn (Builder $q) => $q->whereIn('companies.id', $companyIds))
                    ->orWhereHas('branches', fn (Builder $q) => $q->whereIn('branches.company_id', $companyIds));
            });
    }

    private function ensureVisible(User $user): void
    {
        abort_unless($this->visibleUsers()->whereKey($user->id)->exists(), 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?User $user = null): array
    {
        $actor = $this->currentUser();
        $assignableRoles = collect(Role::cases())
            ->filter(fn (Role $role): bool => $actor->isSuperAdmin() || $role->rank() < $actor->role->rank())
            ->map(fn (Role $role): string => $role->value)
            ->values()
            ->all();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'password' => [$user ? 'nullable' : 'required', 'string', 'min:8'],
            'role' => ['required', Rule::in($user?->is($actor) ? [...$assignableRoles, $actor->role->value] : $assignableRoles)],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'company_ids' => ['array'],
            'company_ids.*' => ['integer', Rule::in($actor->accessibleCompanyIds())],
            'branch_ids' => ['array'],
            'branch_ids.*' => ['integer', Rule::in($actor->accessibleBranchIds())],
        ]);
    }

    /**
     * Company admins are attached to companies; managers and staff to branches.
     *
     * @param  array<string, mixed>  $data
     */
    private function syncAccess(User $user, array $data): void
    {
        $role = Role::from($data['role']);

        if ($role === Role::CompanyAdmin && empty($data['company_ids'])) {
            throw ValidationException::withMessages(['company_ids' => 'Assign at least one company.']);
        }

        if (in_array($role, [Role::BranchManager, Role::Staff], true) && empty($data['branch_ids'])) {
            throw ValidationException::withMessages(['branch_ids' => 'Assign at least one branch.']);
        }

        $companyIds = $role === Role::CompanyAdmin ? $data['company_ids'] : [];
        $branchIds = in_array($role, [Role::BranchManager, Role::Staff], true) ? $data['branch_ids'] : [];

        if ($branchIds !== []) {
            $companyIds = Branch::query()->whereIn('id', $branchIds)->distinct()->pluck('company_id')->all();
        }

        $user->companies()->sync($companyIds);
        $user->branches()->sync($branchIds);
        $user->flushAccessCache();
    }
}
