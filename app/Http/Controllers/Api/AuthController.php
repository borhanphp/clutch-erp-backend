<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\MediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()->where('email', mb_strtolower($credentials['email']))->first();

        if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        if (! $user->is_active) {
            throw ValidationException::withMessages(['email' => 'This account has been deactivated.']);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json([
            'token' => $user->createToken('web')->plainTextToken,
            'user' => self::userPayload($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(self::userPayload($request->user()));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'job_title' => ['nullable', 'string', 'max:255'],
            'current_password' => ['required_with:password', 'nullable', 'current_password:sanctum'],
            'password' => ['nullable', 'string', 'min:8', 'confirmed'],
        ]);

        $user->fill(collect($data)->only(['name', 'phone', 'job_title'])->all());

        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }

        $user->save();

        return response()->json(self::userPayload($user));
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate(['avatar' => MediaStorage::imageRules()]);

        $user->forceFill([
            'avatar_path' => MediaStorage::replace($request->file('avatar'), "avatars/{$user->id}", $user->avatar_path),
        ])->save();

        return response()->json(self::userPayload($user));
    }

    public function removeAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        MediaStorage::delete($user->avatar_path);
        $user->forceFill(['avatar_path' => null])->save();

        return response()->json(self::userPayload($user));
    }

    /**
     * @return array<string, mixed>
     */
    public static function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'job_title' => $user->job_title,
            'avatar_url' => $user->avatar_url,
            'role' => $user->role->value,
            'role_label' => $user->role->label(),
            'is_active' => $user->is_active,
            'last_login_at' => $user->last_login_at,
            'permissions' => [
                'manage_organization' => $user->isSuperAdmin(),
                'manage_companies' => $user->canManageCompanies(),
                'manage_inventory' => $user->canManageInventory(),
            ],
        ];
    }
}
