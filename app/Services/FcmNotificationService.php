<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Zero-dependency Firebase Cloud Messaging HTTP v1 sender using a service account JSON.
 * Set `FIREBASE_CREDENTIALS` in `.env` to the absolute path of the JSON key file.
 */
class FcmNotificationService
{
    public const OWNER_TOPIC = 'owner_alerts';
    public const LITE_OWNER_TOPIC = 'lite_owner_alerts';
    public const APP_SOURCE_MOBILE_POS = 'mobile_pos';
    public const APP_SOURCE_MOBILE_LITE = 'mobile_lite';

    private const PRIVILEGED_ROLE_CODES = [
        'super_admin',
        'superadmin',
        'system_admin',
        'owner',
        'admin',
        'administrator',
        'supervisor',
    ];

    /**
     * Checks whether the incoming mutation originated from Mobile Kasir (`mobile_pos`).
     */
    public static function isFromMobilePos(Request $request, ?object $record = null): bool
    {
        $header = strtolower(trim((string) $request->header('X-App-Source', '')));
        if ($header !== '') {
            return $header === self::APP_SOURCE_MOBILE_POS;
        }

        $payloadSource = strtolower(trim((string) data_get($request->all(), 'metadata.source', '')));
        if ($payloadSource !== '') {
            return $payloadSource === self::APP_SOURCE_MOBILE_POS;
        }

        if ($record !== null) {
            $recordSource = strtolower(trim((string) data_get($record, 'metadata.source', '')));
            if ($recordSource !== '') {
                return $recordSource === self::APP_SOURCE_MOBILE_POS;
            }
        }

        return false;
    }

    /**
     * Checks whether the incoming mutation originated from Mobile Lite (`mobile_lite`).
     */
    public static function isFromMobileLite(Request $request, ?object $record = null): bool
    {
        $header = strtolower(trim((string) $request->header('X-App-Source', '')));
        if ($header !== '') {
            return $header === self::APP_SOURCE_MOBILE_LITE;
        }

        $payloadSource = strtolower(trim((string) data_get($request->all(), 'metadata.source', '')));
        if ($payloadSource !== '') {
            return $payloadSource === self::APP_SOURCE_MOBILE_LITE;
        }

        if ($record !== null) {
            $recordSource = strtolower(trim((string) data_get($record, 'metadata.source', '')));
            if ($recordSource !== '') {
                return $recordSource === self::APP_SOURCE_MOBILE_LITE;
            }
        }

        return false;
    }

    /**
     * Sends personalized notifications to each privileged owner/supervisor device token.
     * The actor receives "Anda" while other recipients see the actor's real name.
     *
     * @param  callable(string $subject): string  $bodyBuilder
     */
    public static function sendToOwners(
        string $title,
        callable $bodyBuilder,
        ?int $actorUserId,
        string $actorName,
        array $data = [],
        string $targetApp = self::APP_SOURCE_MOBILE_POS,
    ): void {
        try {
            $config = self::resolveCredentials();
            if (! $config) {
                return;
            }

            $isLite = $targetApp === self::APP_SOURCE_MOBILE_LITE;
            $tokenColumn = $isLite ? 'fcm_token_lite' : 'fcm_token';
            $channelId = $isLite ? 'lite_notifications' : 'pos_urgent_notifications';
            $defaultActor = $isLite ? 'Admin' : 'Kasir';

            $privilegedEmails = array_map(
                static fn (string $e) => strtolower(trim($e)),
                array_merge(User::getDeveloperEmails(), User::getOwnerEmails()),
            );

            $recipients = User::query()
                ->where('is_active', true)
                ->whereNotNull($tokenColumn)
                ->where($tokenColumn, '!=', '')
                ->where(function ($query) use ($privilegedEmails): void {
                    $query->whereHas('roles', function ($roleQuery): void {
                        $roleQuery->whereIn('code', self::PRIVILEGED_ROLE_CODES);
                    });
                    if (! empty($privilegedEmails)) {
                        $query->orWhereIn(\Illuminate\Support\Facades\DB::raw('LOWER(email)'), $privilegedEmails);
                    }
                })
                ->get(['id', $tokenColumn]);

            if ($recipients->isEmpty()) {
                return;
            }

            $normalizedActor = trim($actorName) !== '' ? trim($actorName) : $defaultActor;
            $baseData = array_map(static fn ($v) => (string) $v, array_merge($data, [
                'source' => $targetApp,
                'actor_user_id' => (string) ($actorUserId ?? ''),
            ]));

            $sentTokens = [];
            foreach ($recipients as $recipient) {
                $token = trim((string) $recipient->{$tokenColumn});
                if ($token === '' || isset($sentTokens[$token])) {
                    continue;
                }
                $sentTokens[$token] = true;

                $isSelf = $actorUserId !== null && (int) $recipient->id === $actorUserId;
                $subject = $isSelf ? 'Anda' : $normalizedActor;
                $body = $bodyBuilder($subject);

                $res = self::postMessage($config['project_id'], $config['access_token'], [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => $baseData,
                    'android' => [
                        'priority' => 'high',
                        'notification' => [
                            'channel_id' => $channelId,
                            'sound' => 'default',
                        ],
                    ],
                ]);

                if ($res && ($res['status'] === 404 || str_contains($res['body'], 'UNREGISTERED'))) {
                    User::query()->where('id', $recipient->id)->update([$tokenColumn => null]);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('FCM sendToOwners failed: '.$e->getMessage());
        }
    }

    public static function sendToOwnerTopic(string $title, string $body, array $data = []): void
    {
        try {
            $config = self::resolveCredentials();
            if (! $config) {
                return;
            }

            self::postMessage($config['project_id'], $config['access_token'], [
                'topic' => self::OWNER_TOPIC,
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'data' => array_map(static fn ($v) => (string) $v, $data),
                'android' => [
                    'priority' => 'high',
                    'notification' => [
                        'channel_id' => 'pos_urgent_notifications',
                        'sound' => 'default',
                    ],
                ],
            ]);
        } catch (\Throwable $e) {
            Log::warning('FCM sendToOwnerTopic failed: '.$e->getMessage());
        }
    }

    /**
     * @return array{project_id: string, access_token: string}|null
     */
    private static function resolveCredentials(): ?array
    {
        $credPath = env('FIREBASE_CREDENTIALS');
        if (empty($credPath) || ! is_file($credPath)) {
            return null;
        }

        $creds = json_decode((string) file_get_contents($credPath), true);
        $projectId = $creds['project_id'] ?? null;
        if (! is_array($creds) || empty($projectId)) {
            return null;
        }

        $accessToken = self::getAccessToken($creds);
        if (! $accessToken) {
            return null;
        }

        return ['project_id' => (string) $projectId, 'access_token' => $accessToken];
    }

    /**
     * @return array{status: int, body: string}|null
     */
    private static function postMessage(string $projectId, string $accessToken, array $message): ?array
    {
        $res = Http::withToken($accessToken)
            ->timeout(6)
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => $message,
            ]);

        return ['status' => $res->status(), 'body' => $res->body()];
    }

    private static function getAccessToken(array $creds): ?string
    {
        $cached = Cache::get('fcm_oauth_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $clientEmail = $creds['client_email'] ?? '';
        $privateKey = $creds['private_key'] ?? '';
        $tokenUri = $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        if ($clientEmail === '' || $privateKey === '') {
            return null;
        }

        $now = time();
        $header = self::base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = self::base64UrlEncode((string) json_encode([
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $signature = '';
        if (! openssl_sign("{$header}.{$payload}", $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            return null;
        }
        $jwt = "{$header}.{$payload}.".self::base64UrlEncode($signature);

        $res = Http::asForm()->timeout(6)->post($tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        $token = $res->successful() ? ($res->json('access_token') ?: null) : null;
        if (is_string($token) && $token !== '') {
            Cache::put('fcm_oauth_access_token', $token, now()->addMinutes(50));
            return $token;
        }

        return null;
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
