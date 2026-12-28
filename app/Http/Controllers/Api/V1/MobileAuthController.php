<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Organization\Models\Employee;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class MobileAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $loginInput = trim($validated['email']);

        $user = User::query()
            ->where('email', $loginInput)
            ->orWhere('phone', $loginInput)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email/Nomor HP atau password yang Anda masukkan salah.'],
            ]);
        }

        return $this->issueTokenResponse($user, $validated['device_name'] ?? null, $request);
    }

    public function google(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $verify = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $validated['id_token'],
        ]);

        if (! $verify->ok()) {
            return response()->json([
                'success' => false,
                'message' => 'Token Google tidak valid atau sudah kedaluwarsa.',
            ], 401);
        }

        $googleEmail = strtolower(trim((string) $verify->json('email', '')));
        $emailVerified = $verify->json('email_verified');
        if ($googleEmail === '' || ($emailVerified !== true && $emailVerified !== 'true')) {
            return response()->json([
                'success' => false,
                'message' => 'Email akun Google belum terverifikasi.',
            ], 401);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$googleEmail])->first();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Google ini belum terdaftar di sistem toko. Hubungi Owner.',
            ], 403);
        }

        return $this->issueTokenResponse($user, $validated['device_name'] ?? null, $request);
    }

    private function issueTokenResponse(User $user, ?string $deviceNameInput, Request $request): JsonResponse
    {
        if ($user->is_active === false) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda sedang dinonaktifkan. Silakan hubungi Owner toko.',
            ], 403);
        }

        $email = strtolower((string) $user->email);
        $isPrivileged = $user->isPrivileged()
            || in_array($email, array_merge(\App\Models\User::getDeveloperEmails(), \App\Models\User::getOwnerEmails()), true)
            || $user->hasAnyRoleCodes(['super_admin', 'owner', 'admin']);
        $hasActiveRole = $user->roles()->where('roles.is_active', true)->exists();
        $hasAccessGroup = $user->accessGroups()->exists();

        if (! $isPrivileged && ! $hasActiveRole && ! $hasAccessGroup) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda belum memiliki peran toko yang sah. Hubungi Owner untuk mengaktifkan akses Anda.',
            ], 403);
        }

        $restrictionMessage = app(\App\Support\Backend\BackendResourceAccessService::class)->getUserTimeRestrictionMessage($user);
        if ($restrictionMessage) {
            return response()->json([
                'success' => false,
                'message' => $restrictionMessage,
            ], 403);
        }

        if (! $isPrivileged && ! $this->hasActiveEmployeeRecord($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda belum terdaftar sebagai karyawan aktif toko. Hubungi Owner.',
            ], 403);
        }

        $user->update(['last_login_at' => now()]);

        $source = strtolower(trim((string) $request->header('X-App-Source', '')));
        $appPrefix = match ($source) {
            \App\Services\FcmNotificationService::APP_SOURCE_MOBILE_LITE => 'mobile_lite:',
            \App\Services\FcmNotificationService::APP_SOURCE_MOBILE_POS => 'mobile_pos:',
            default => '',
        };

        // Limit non-privileged staff accounts to 1 active device per app (never cross-app).
        if (! $isPrivileged && $appPrefix !== '') {
            $user->tokens()->where('name', 'like', $appPrefix.'%')->delete();
        }

        $rawDeviceName = ! empty($deviceNameInput) ? trim($deviceNameInput) : 'Mobile Device';
        $deviceName = $appPrefix !== '' && ! str_starts_with($rawDeviceName, $appPrefix)
            ? $appPrefix.$rawDeviceName
            : $rawDeviceName;
        $token = $user->createToken($deviceName)->plainTextToken;

        $user->loadMissing(['roles', 'accessGroups', 'branches']);

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $this->formatUser($user),
            ],
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->loadMissing(['roles', 'accessGroups.permissions', 'branches']);

        return response()->json([
            'success' => true,
            'data' => $this->formatUser($user),
        ]);
    }

    public function updateAvatar(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'avatar_asset' => [
                'required',
                'string',
                'max:120',
                'regex:/^assets\/images\/avatars\/avatar_(0[1-9]|1[0-2])\.png$/',
            ],
        ]);

        $user = $request->user();
        $user->update(['avatar_asset' => $validated['avatar_asset']]);

        return response()->json([
            'success' => true,
            'data' => ['avatar_asset' => $user->avatar_asset],
        ]);
    }

    public function updateFcmToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fcm_token' => ['required', 'string', 'max:512'],
        ]);

        $token = trim($validated['fcm_token']);
        $user = $request->user();
        $source = strtolower(trim((string) $request->header('X-App-Source', '')));
        $column = $source === \App\Services\FcmNotificationService::APP_SOURCE_MOBILE_LITE
            ? 'fcm_token_lite'
            : 'fcm_token';

        // Detach this device token from any previous user to prevent cross-account alerts.
        User::query()
            ->where('id', '!=', $user->id)
            ->where($column, $token)
            ->update([$column => null]);

        $user->update([$column => $token]);

        return response()->json([
            'success' => true,
        ]);
    }

    private function hasActiveEmployeeRecord(User $user): bool
    {
        $email = strtolower(trim((string) $user->email));
        $name = strtolower(trim((string) $user->name));

        return Employee::query()
            ->where(function ($query): void {
                $query->where('is_active', true)->orWhereNull('is_active');
            })
            ->where(function ($query) use ($user, $email, $name): void {
                $query->where('user_id', $user->id);
                if ($email !== '') {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }
                if ($name !== '') {
                    $query->orWhereRaw('LOWER(full_name) = ?', [$name]);
                }
            })
            ->exists();
    }

    private function formatUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'avatar_asset' => $user->avatar_asset,
            'is_active' => (bool) ($user->is_active ?? true),
            'roles' => $user->roles->pluck('code')->all(),
            'access_groups' => $user->accessGroups->pluck('name')->all(),
            'abilities' => app(\App\Support\Backend\BackendResourceAccessService::class)->abilitiesMapFor($user),
            'branches' => $user->branches->map(fn ($b) => ['id' => $b->id, 'name' => $b->name])->all(),
        ];
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $source = strtolower(trim((string) $request->header('X-App-Source', '')));
            $column = $source === \App\Services\FcmNotificationService::APP_SOURCE_MOBILE_LITE
                ? 'fcm_token_lite'
                : 'fcm_token';
            $user->update([$column => null]);
            if ($user->currentAccessToken()) {
                $user->currentAccessToken()->delete();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Sesi berhasil diakhiri (logout).',
        ]);
    }
}
