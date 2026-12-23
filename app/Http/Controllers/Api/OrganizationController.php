<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganizationController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'organization' => $organization = $this->organization(),
            'stats' => [
                'companies' => $organization->companies()->count(),
                'branches' => $organization->branches()->count(),
                'users' => $organization->users()->count(),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->requireSuperAdmin();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'tagline' => ['nullable', 'string', 'max:60'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'website' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'timezone' => ['required', 'timezone'],
            'date_format' => ['required', 'string', 'max:32'],
        ]);

        $organization = $this->organization();
        $organization->update([...$data, 'currency' => strtoupper($data['currency'])]);

        return response()->json($organization);
    }

    /**
     * Upload or replace the logo shown at the top of the sidebar.
     */
    public function uploadLogo(Request $request): JsonResponse
    {
        $this->requireSuperAdmin();

        $request->validate(['logo' => MediaStorage::imageRules()]);

        $organization = $this->organization();
        $organization->forceFill([
            'logo_path' => MediaStorage::replace($request->file('logo'), 'organization', $organization->logo_path),
        ])->save();

        return response()->json($organization);
    }

    public function removeLogo(): JsonResponse
    {
        $this->requireSuperAdmin();

        $organization = $this->organization();
        MediaStorage::delete($organization->logo_path);
        $organization->forceFill(['logo_path' => null])->save();

        return response()->json($organization);
    }
}
