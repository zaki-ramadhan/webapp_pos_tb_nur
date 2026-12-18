<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as OAuthUser;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

class GoogleLoginController extends Controller
{
    public function redirect(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $usePopup = $request->query('popup') === '1';

        if (Auth::check()) {
            if ($usePopup) {
                return $this->respondWithPopupSuccess('Berhasil masuk dengan Google.');
            }
            return redirect()->intended(route('dashboard'));
        }

        if (! $this->hasGoogleCredentials()) {
            if ($usePopup) {
                return $this->respondWithPopupError('Login Google belum dikonfigurasi.');
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => 'Login Google belum dikonfigurasi.',
                ]);
        }

        $stateToken = Str::random(40);
        $request->session()->put('google_oauth_state', $stateToken);
        $request->session()->put('google_oauth_popup', $usePopup);

        /** @var \Laravel\Socialite\Two\GoogleProvider $driver */
        $driver = Socialite::driver('google');

        return $driver
            ->stateless()
            ->with([
                'state' => $stateToken,
                'prompt' => 'select_account',
            ])
            ->redirect();
    }

    public function callback(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $sessionState = $request->session()->pull('google_oauth_state');
        $usePopup = (bool) $request->session()->pull('google_oauth_popup', false) || $request->query('state') === 'popup';

        if ($sessionState && ! hash_equals($sessionState, (string) $request->query('state'))) {
            $errorMsg = 'Sesi autentikasi Google tidak valid atau kedaluwarsa. Silakan coba lagi.';
            if ($usePopup) {
                return $this->respondWithPopupError($errorMsg);
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => $errorMsg,
                ]);
        }

        if (Auth::check()) {
            if ($usePopup) {
                return $this->respondWithPopupSuccess('Berhasil masuk dengan Google.');
            }
            return redirect()->intended(route('dashboard'));
        }

        if (! $this->hasGoogleCredentials()) {
            if ($usePopup) {
                return $this->respondWithPopupError('Login Google belum dikonfigurasi.');
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => 'Login Google belum dikonfigurasi.',
                ]);
        }

        try {
            /** @var \Laravel\Socialite\Two\GoogleProvider $driver */
            $driver = Socialite::driver('google');
            $driver->stateless();

            $guzzleOptions = [
                'timeout' => 15,
                'connect_timeout' => 10,
            ];
            if (app()->environment('local') && (bool) config('services.google.insecure_skip_verify', false)) {
                $guzzleOptions['verify'] = false;
            }

            $guzzleClient = new \GuzzleHttp\Client($guzzleOptions);
            if (method_exists($driver, 'setHttpClient')) {
                $driver->setHttpClient($guzzleClient);
            }

            /** @var OAuthUser $oauthUser */
            $oauthUser = $driver->user();
        } catch (Throwable $exception) {
            report($exception);

            $errorMsg = 'Gagal melakukan autentikasi dengan akun Google. Silakan coba beberapa saat lagi atau masuk dengan email dan password.';

            if ($usePopup) {
                return $this->respondWithPopupError($errorMsg);
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => $errorMsg,
                ]);
        }

        $email = Str::lower(trim((string) $oauthUser->getEmail()));

        if ($email === '') {
            if ($usePopup) {
                return $this->respondWithPopupError('Akun Google Anda tidak memiliki email yang dapat digunakan.');
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => 'Akun Google Anda tidak memiliki email yang dapat digunakan.',
                ]);
        }

        $user = $this->resolveUser($oauthUser, $email);

        if ($user === null) {
            $user = $this->createUserFromGoogle($oauthUser, $email);
        }

        $email = strtolower((string) $user->email);
        $developerEmails = \App\Models\User::getDeveloperEmails();
        if ($user->isSystemAdmin() || in_array($email, $developerEmails, true)) {
            if (! (bool) $user->is_active) {
                $user->forceFill(['is_active' => true])->save();
            }
            $superAdminRole = \App\Domain\Identity\Models\Role::where('code', 'super_admin')->first();
            if ($superAdminRole && ! $user->roles()->where('code', 'super_admin')->exists()) {
                $user->roles()->syncWithoutDetaching([$superAdminRole->id]);
            }
        } elseif ($this->supportsUserActivation() && ! (bool) $user->is_active) {
            if ($usePopup) {
                return $this->respondWithPopupError('Akun Anda telah dinonaktifkan oleh Owner. Silakan hubungi pemilik toko.');
            }
            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => 'Akun Anda telah dinonaktifkan oleh Owner. Silakan hubungi pemilik toko.',
                ]);
        }

        $this->syncGoogleIdentity($user, $oauthUser);

        $isSuperAdmin = $user->isSystemAdmin();
        $isOwner = $user->isOwner();
        $user->loadMissing('accessGroups');

        if (! $isOwner && $user->accessGroups->isEmpty()) {
            if ($usePopup) {
                return $this->respondWithPopupError("Akun Anda ({$user->email}) belum memiliki Hak Akses. Silakan hubungi Pemilik Toko (Owner) untuk mengaktifkan akses Anda.");
            }

            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => "Akun Anda ({$user->email}) belum memiliki Hak Akses. Silakan hubungi Pemilik Toko (Owner) untuk mengaktifkan akses akun Anda.",
                ]);
        }
        $restrictionMessage = app(\App\Support\Backend\BackendResourceAccessService::class)->getUserTimeRestrictionMessage($user);
        if ($restrictionMessage) {
            if ($usePopup) {
                return $this->respondWithPopupError($restrictionMessage);
            }

            return redirect()
                ->route('home')
                ->withErrors([
                    'auth' => $restrictionMessage,
                ]);
        }

        Auth::login($user);
        $request->session()->regenerate();

        if ($usePopup) {
            return $this->respondWithPopupSuccess('Berhasil masuk dengan Google.');
        }

        return redirect()
            ->route('dashboard')
            ->with('status', 'Berhasil masuk dengan Google.');
    }

    private function resolveUser(OAuthUser $oauthUser, string $email): ?User
    {
        $query = User::query()->whereRaw('LOWER(email) = ?', [$email]);

        if ($this->supportsGoogleIdentity()) {
            $googleId = trim((string) $oauthUser->getId());

            if ($googleId !== '') {
                $query->orWhere('google_id', $googleId);
            }
        }

        return $query->first();
    }

    private function createUserFromGoogle(OAuthUser $oauthUser, string $email): User
    {
        $attributes = [
            'name' => trim((string) ($oauthUser->getName() ?: $oauthUser->getNickname() ?: $email)),
            'email' => $email,
            'password' => Hash::make(Str::password(32)),
        ];

        // Auto-lookup phone number from employees table if available
        $employee = \Illuminate\Support\Facades\DB::table('employees')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();
        if ($employee && !empty($employee->mobile_phone)) {
            $attributes['phone'] = preg_replace('/[^\d+]/', '', $employee->mobile_phone);
        }

        if ($this->supportsGoogleIdentity()) {
            $attributes['google_id'] = trim((string) $oauthUser->getId()) ?: null;
            $attributes['google_avatar'] = $oauthUser->getAvatar();
        }

        if ($this->supportsUserActivation()) {
            $attributes['is_active'] = true;
        }

        if ($this->supportsLastLoginTracking()) {
            $attributes['last_login_at'] = now();
        }

        if ($this->supportsEmailVerification()) {
            $attributes['email_verified_at'] = now();
        }

        $user = User::query()->create($attributes);

        try {
            $privilegedList = array_merge(User::getDeveloperEmails(), User::getOwnerEmails());
            $isOwner = in_array(strtolower($email), $privilegedList, true);
            if ($isOwner) {
                $role = \App\Domain\Identity\Models\Role::where('code', 'super_admin')->first();
                if ($role) {
                    $user->roles()->syncWithoutDetaching([$role->id]);
                }

                $targetGroup = \App\Domain\Identity\Models\AccessGroup::where('code', 'OWNER')->first();
                if ($targetGroup) {
                    $user->accessGroups()->syncWithoutDetaching([$targetGroup->id]);
                }
            } elseif ($employee) {
                $role = \App\Domain\Identity\Models\Role::where('code', 'operator')->orWhere('code', 'kasir')->first();
                if ($role) {
                    $user->roles()->syncWithoutDetaching([$role->id]);
                }

                $targetGroup = \App\Domain\Identity\Models\AccessGroup::where('code', 'KASIR')->first();
                if ($targetGroup) {
                    $user->accessGroups()->syncWithoutDetaching([$targetGroup->id]);
                }
            }
        } catch (\Throwable $e) {
            // Ignore if tables not yet seeded
        }

        return $user;
    }

    private function syncGoogleIdentity(User $user, OAuthUser $oauthUser): void
    {
        $attributes = [];

        if (empty($user->phone)) {
            $empPhone = \Illuminate\Support\Facades\DB::table('employees')
                ->whereRaw('LOWER(email) = ?', [strtolower((string) $user->email)])
                ->value('mobile_phone');
            if ($empPhone) {
                $attributes['phone'] = preg_replace('/[^\d+]/', '', $empPhone);
            }
        }

        if ($this->supportsGoogleIdentity()) {
            $googleId = trim((string) $oauthUser->getId());

            if ($googleId !== '') {
                $attributes['google_id'] = $googleId;
            }

            $attributes['google_avatar'] = $oauthUser->getAvatar();
        }

        if ($this->supportsLastLoginTracking()) {
            $attributes['last_login_at'] = now();
        }

        if ($this->supportsEmailVerification() && $user->email_verified_at === null) {
            $attributes['email_verified_at'] = now();
        }

        if ($attributes !== []) {
            $user->forceFill($attributes)->save();
        }

        try {
            $email = strtolower((string) $user->email);
            $privilegedList = array_merge(User::getDeveloperEmails(), User::getOwnerEmails());
            $isOwner = in_array($email, $privilegedList, true);

            if ($isOwner) {
                $role = \App\Domain\Identity\Models\Role::where('code', 'super_admin')->first();
                if ($role) {
                    $user->roles()->syncWithoutDetaching([$role->id]);
                }

                $targetGroup = \App\Domain\Identity\Models\AccessGroup::where('code', 'OWNER')->first();
                if ($targetGroup) {
                    $user->accessGroups()->sync([$targetGroup->id]);
                }
            }
        } catch (\Throwable) {
            // Ignore if access groups table not available
        }
    }

    private function hasGoogleCredentials(): bool
    {
        return filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'));
    }

    private function supportsGoogleIdentity(): bool
    {
        return Schema::hasColumn('users', 'google_id')
            && Schema::hasColumn('users', 'google_avatar');
    }

    private function supportsUserActivation(): bool
    {
        return Schema::hasColumn('users', 'is_active');
    }

    private function supportsLastLoginTracking(): bool
    {
        return Schema::hasColumn('users', 'last_login_at');
    }

    private function supportsEmailVerification(): bool
    {
        return Schema::hasColumn('users', 'email_verified_at');
    }

    private function respondWithPopupSuccess(string $message): \Illuminate\Http\Response
    {
        $html = sprintf('
            <!DOCTYPE html>
            <html>
            <head>
                <title>Autentikasi Berhasil</title>
                <style>
                    body { font-family: sans-serif; display: flex; flex-direction: column; justify-content: center; align-items: center; height: 100vh; margin: 0; background-color: #f8fafc; color: #334155; }
                    .loader { border: 3px solid #f3f3f3; border-top: 3px solid #3b82f6; border-radius: 50%%; width: 24px; height: 24px; animation: spin 1s linear infinite; margin-bottom: 12px; }
                    @keyframes spin { 0%% { transform: rotate(0deg); } 100%% { transform: rotate(360deg); } }
                </style>
            </head>
            <body>
                <div class="loader"></div>
                <p>Autentikasi berhasil, mengalihkan...</p>
                <script>
                    (function() {
                        // BroadcastChannel: COOP-safe, same-origin
                        try {
                            var bc = new BroadcastChannel("google_auth");
                            bc.postMessage({ status: "success", message: %s });
                            bc.close();
                        } catch(e) {
                            // Fallback: postMessage via window.opener
                            if (window.opener) {
                                try { window.opener.postMessage({ status: "success", message: %s }, window.location.origin); } catch(e2) {}
                            }
                        }

                        // Always close popup — never redirect it to dashboard
                        setTimeout(function() {
                            window.close();
                        }, 300);
                    })();
                </script>
            </body>
            </html>
        ', json_encode($message), json_encode($message), json_encode(route('dashboard')));

        return response($html)->header('Content-Type', 'text/html');
    }

    private function respondWithPopupError(string $message): \Illuminate\Http\Response
    {
        $html = sprintf('
            <!DOCTYPE html>
            <html>
            <head>
                <title>Autentikasi Gagal</title>
                <style>
                    body { font-family: sans-serif; display: flex; flex-direction: column; justify-content: center; align-items: center; height: 100vh; margin: 0; background-color: #f8fafc; color: #334155; }
                    .loader { border: 3px solid #f3f3f3; border-top: 3px solid #ef4444; border-radius: 50%%; width: 24px; height: 24px; animation: spin 1s linear infinite; margin-bottom: 12px; }
                    @keyframes spin { 0%% { transform: rotate(0deg); } 100%% { transform: rotate(360deg); } }
                </style>
            </head>
            <body>
                <div class="loader"></div>
                <p>Menutup...</p>
                <script>
                    (function() {
                        var msg = %s;
                        try {
                            var bc = new BroadcastChannel("google_auth");
                            bc.postMessage({ status: "error", message: msg });
                            bc.close();
                        } catch(e) {}

                        if (window.opener && !window.opener.closed) {
                            try {
                                window.opener.postMessage({ status: "error", message: msg }, window.location.origin);
                            } catch(e) {}
                        }

                        try { window.close(); } catch(e) {}
                        setTimeout(function() {
                            try { window.close(); } catch(e) {}
                        }, 50);
                    })();
                </script>
            </body>
            </html>
        ', json_encode($message));

        return response($html)->header('Content-Type', 'text/html');
    }
}
