<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Organizations as the platform sees them. Registering one creates the organization,
 * its first company and its super admin, who sets up everything else in the app.
 */
class OrganizationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $organizations = Organization::query()
            ->withCount(['companies', 'branches', 'users'])
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                $term = $this->likeTerm($request->string('search'));
                $query->where(fn (Builder $q) => $q->whereRaw('LOWER(name) LIKE ?', [$term])->orWhereRaw('LOWER(email) LIKE ?', [$term]));
            })
            ->latest('id')
            ->paginate($this->perPage($request, 20));

        return response()->json($organizations);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->profileRules(),
            'company_name' => ['required', 'string', 'max:255'],
            'company_code' => ['required', 'string', 'max:12', 'alpha_dash'],
            'admin_name' => ['required', 'string', 'max:255'],
            'admin_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'admin_password' => ['required', 'string', 'min:8'],
        ]);

        $organization = DB::transaction(function () use ($data): Organization {
            $organization = Organization::query()->create($this->profile($data));

            $organization->companies()->create([
                'name' => $data['company_name'],
                'code' => strtoupper($data['company_code']),
                'currency' => $organization->currency,
            ]);

            $organization->users()->create([
                'name' => $data['admin_name'],
                'email' => mb_strtolower($data['admin_email']),
                'password' => $data['admin_password'],
                'role' => Role::SuperAdmin,
            ]);

            return $organization;
        });

        return response()->json($this->detail($organization), 201);
    }

    public function show(Organization $organization): JsonResponse
    {
        return response()->json($this->detail($organization));
    }

    public function update(Request $request, Organization $organization): JsonResponse
    {
        $organization->update($this->profile($request->validate($this->profileRules())));

        return response()->json($this->detail($organization));
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function profileRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'timezone' => ['required', 'timezone'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function profile(array $data): array
    {
        return [
            ...collect($data)->only(['name', 'legal_name', 'email', 'phone', 'website', 'address', 'timezone'])->all(),
            'currency' => strtoupper($data['currency']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Organization $organization): array
    {
        $organization->loadCount(['companies', 'branches', 'users']);

        return [
            ...$organization->toArray(),
            'companies' => $organization->companies()->withCount('branches')->orderBy('name')->get(['id', 'organization_id', 'name', 'code', 'color', 'logo_path', 'is_active', 'created_at']),
            'admins' => $organization->users()
                ->where('role', Role::SuperAdmin->value)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'is_active', 'last_login_at', 'avatar_path'])
                ->map(fn (User $user): array => $user->only(['id', 'name', 'email', 'is_active', 'last_login_at', 'avatar_url'])),
        ];
    }
}
