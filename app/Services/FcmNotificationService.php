<?php

namespace App\Services;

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

    public static function sendToOwnerTopic(string $title, string $body, array $data = []): void
    {
        try {
            $credPath = env('FIREBASE_CREDENTIALS');
            if (empty($credPath) || ! is_file($credPath)) {
                return;
            }

            $creds = json_decode((string) file_get_contents($credPath), true);
            $projectId = $creds['project_id'] ?? null;
            if (! is_array($creds) || empty($projectId)) {
                return;
            }

            $accessToken = self::getAccessToken($creds);
            if (! $accessToken) {
                return;
            }

            $stringData = array_map(static fn ($v) => (string) $v, $data);

            Http::withToken($accessToken)
                ->timeout(6)
                ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                    'message' => [
                        'topic' => self::OWNER_TOPIC,
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                        ],
                        'data' => $stringData,
                        'android' => [
                            'priority' => 'high',
                            'notification' => [
                                'channel_id' => 'pos_urgent_notifications',
                                'sound' => 'default',
                            ],
                        ],
                    ],
                ]);
        } catch (\Throwable $e) {
            Log::warning('FCM sendToOwnerTopic failed: '.$e->getMessage());
        }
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

