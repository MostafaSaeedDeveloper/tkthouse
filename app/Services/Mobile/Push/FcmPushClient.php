<?php

namespace App\Services\Mobile\Push;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Firebase Cloud Messaging HTTP v1 (https://firebase.google.com/docs/cloud-messaging/send/v1-api).
 * Authenticates with a service account (OAuth 2.0 JWT bearer grant, RS256) and caches the access token.
 */
class FcmPushClient implements PushClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function configured(): bool
    {
        return filled(config('push.fcm.project_id')) && $this->credentials() !== null;
    }

    public function send(string $deviceToken, PushMessage $message, ?string $locale = null): PushResult
    {
        if (! $this->configured()) {
            return PushResult::Failed;
        }

        try {
            $response = Http::timeout((int) config('push.fcm.timeout', 10))
                ->withToken($this->accessToken())
                ->post('https://fcm.googleapis.com/v1/projects/'.config('push.fcm.project_id').'/messages:send', [
                    'message' => [
                        'token' => $deviceToken,
                        'notification' => ['title' => $message->title, 'body' => $message->body],
                        'data' => $message->payloadData(),
                        'android' => ['priority' => 'HIGH', 'notification' => ['channel_id' => $message->channel, 'sound' => 'default']],
                        'apns' => ['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'default']]],
                    ],
                ]);
        } catch (Throwable $e) {
            Log::warning('FCM send failed (network).', ['error' => $e->getMessage()]);

            return PushResult::Retry;
        }

        if ($response->successful()) {
            return PushResult::Sent;
        }

        $status = $response->status();
        $code = (string) data_get($response->json(), 'error.details.0.errorCode', data_get($response->json(), 'error.status', ''));

        if ($status === 404 || in_array($code, ['UNREGISTERED', 'INVALID_ARGUMENT'], true) && str_contains((string) $response->body(), 'registration token')) {
            return PushResult::InvalidToken;
        }
        if ($status === 401) {
            Cache::forget($this->cacheKey());

            return PushResult::Retry;
        }
        if ($status === 429 || $status >= 500) {
            return PushResult::Retry;
        }

        Log::warning('FCM send rejected.', ['status' => $status, 'code' => $code]);

        return PushResult::Failed;
    }

    private function accessToken(): string
    {
        return Cache::remember($this->cacheKey(), now()->addMinutes(50), function () {
            $creds = $this->credentials();
            $now = time();
            $jwt = $this->jwt([
                'iss' => $creds['client_email'],
                'scope' => self::SCOPE,
                'aud' => $creds['token_uri'] ?? 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ], $creds['private_key']);

            $response = Http::asForm()->timeout(10)->post($creds['token_uri'] ?? 'https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ])->throw();

            return (string) $response->json('access_token');
        });
    }

    /** @param array<string, mixed> $claims */
    private function jwt(array $claims, string $privateKey): string
    {
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode($claims));
        if (! openssl_sign($unsigned, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the FCM assertion.');
        }

        return $unsigned.'.'.$b64($signature);
    }

    /** @return array{client_email: string, private_key: string, token_uri?: string}|null */
    private function credentials(): ?array
    {
        $raw = config('push.fcm.credentials_base64');
        if (! filled($raw)) {
            return null;
        }
        $json = json_decode((string) base64_decode((string) $raw, true), true);

        return is_array($json) && isset($json['client_email'], $json['private_key']) ? $json : null;
    }

    private function cacheKey(): string
    {
        return 'push:fcm:access-token:'.md5((string) config('push.fcm.project_id'));
    }
}
