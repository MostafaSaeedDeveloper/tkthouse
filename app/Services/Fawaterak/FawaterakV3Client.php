<?php

namespace App\Services\Fawaterak;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin HTTP client for Fawaterk API v3, written strictly from the official OpenAPI reference (https://app.fawaterk.com/documentation):
 *   POST /oauth/token                    client_credentials -> Bearer access token (JSON)
 *   GET  /api/v3/getTrPaymentmethods     payment methods enabled for API integration
 *   POST /api/v3/createTransaction       hosted checkout (no payment_method_id) or direct payment
 *   POST /api/v3/getTransactionData      by intent_key
 *   POST /api/v3/refund/{refundTypes,refundReasons,index,create,delete}   GET /api/v3/refund/details/{id}
 * Nothing else is called. The documentation states no rate limits and no idempotency mechanism, so: createTransaction and refund/create
 * are NEVER retried automatically (a retry could create a second payment/refund); read-only calls retry only on transport errors / 5xx.
 */
class FawaterakV3Client
{
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 20;

    // ------------------------------------------------------------------ auth

    public function accessToken(FawaterakV3Credentials $c, bool $fresh = false): string
    {
        $this->assertUsable($c);
        $cacheKey = 'fawaterak:v3:token:'.$c->fingerprint();

        if (! $fresh && ($cached = Cache::get($cacheKey))) {
            try {
                return Crypt::decryptString($cached);
            } catch (\Throwable) {
                Cache::forget($cacheKey);
            }
        }

        try {
            $response = $this->http($c)->retry(2, 250, fn ($e) => $e instanceof ConnectionException, throw: false)->post('/oauth/token', [
                'grant_type' => 'client_credentials',
                'client_id' => $c->clientId,
                'client_secret' => $c->clientSecret,
            ]);
        } catch (ConnectionException $e) {
            throw new FawaterakV3Exception('Fawaterk could not be reached for authentication (timeout / network).');
        }

        if (! $response->successful()) {
            $definitive = in_array($response->status(), [400, 401, 403], true);
            throw new FawaterakV3Exception($definitive
                ? 'Fawaterk rejected the v3 OAuth client credentials (HTTP '.$response->status().'). Check client ID / secret.'
                : 'Fawaterk authentication is unavailable (HTTP '.$response->status().').', $response->status(), $definitive);
        }

        $token = $response->json('access_token');
        if (! is_string($token) || $token === '') {
            throw new FawaterakV3Exception('Fawaterk returned an unexpected authentication response (no access token).', $response->status());
        }

        $ttl = (int) config('payments.fawaterak.v3.token_cache_seconds', 3600);
        $expires = $response->json('expires_in');
        if (is_numeric($expires)) {
            $ttl = min($ttl, max(0, (int) $expires - 300));
        }
        if ($ttl > 0) {
            Cache::put($cacheKey, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    // ------------------------------------------------------------------ endpoints

    /** @return list<array{payment_method_id:int,name_en:?string,name_ar:?string,redirect:?string}> */
    public function paymentMethods(FawaterakV3Credentials $c): array
    {
        $json = $this->send($c, 'GET', '/api/v3/getTrPaymentmethods', null, idempotent: true);
        $data = $json['data'] ?? null;
        if (! is_array($data)) {
            throw new FawaterakV3Exception('Fawaterk returned an unexpected payment-methods response.');
        }

        $out = [];
        foreach ($data as $m) {
            if (is_array($m) && isset($m['payment_method_id']) && is_numeric($m['payment_method_id'])) {
                $out[] = [
                    'payment_method_id' => (int) $m['payment_method_id'],
                    'name_en' => isset($m['name_en']) ? (string) $m['name_en'] : null,
                    'name_ar' => isset($m['name_ar']) ? (string) $m['name_ar'] : null,
                    'redirect' => isset($m['redirect']) ? (string) $m['redirect'] : null,
                ];
            }
        }

        return $out;
    }

    /**
     * Creates the payment intent. NOT retried. Returns the validated essentials only.
     *
     * @return array{intent_key: string, url: string, expires_in: ?int, raw_keys: list<string>}
     */
    public function createTransaction(FawaterakV3Credentials $c, array $payload): array
    {
        $json = $this->send($c, 'POST', '/api/v3/createTransaction', $payload, idempotent: false);

        if (strtolower((string) ($json['status'] ?? '')) !== 'success') {
            throw new FawaterakV3Exception($this->apiMessage($json) ?: 'Fawaterk did not accept the payment request.', null, true);
        }

        $intent = data_get($json, 'data.intent_key');
        if (! is_string($intent) || ! preg_match('/^[A-Za-z0-9_-]{8,120}$/', $intent)) {
            Log::error('Fawaterk v3 createTransaction answered without a usable intent_key.', $this->responseShape($json));
            throw new FawaterakV3Exception('Fawaterk did not return a valid intent_key, so the payment cannot be verified later.');
        }

        // Hosted checkout -> data.url. Direct payment / redirectOption -> data.payment_data.redirectTo (cards). Both documented.
        $url = null;
        foreach ([data_get($json, 'data.url'), data_get($json, 'data.payment_data.redirectTo')] as $candidate) {
            if (is_string($candidate) && $this->isHttpsUrl($candidate)) {
                $url = trim($candidate);
                break;
            }
        }
        if ($url === null) {
            Log::error('Fawaterk v3 createTransaction answered without a usable URL.', $this->responseShape($json));
            throw new FawaterakV3Exception('Fawaterk did not return a usable checkout URL.');
        }

        $expires = data_get($json, 'data.expires_in');

        return ['intent_key' => $intent, 'url' => $url, 'expires_in' => is_numeric($expires) ? (int) $expires : null, 'raw_keys' => array_keys((array) ($json['data'] ?? []))];
    }

    /**
     * @return array<string, mixed>|null the "data" object, or null when Fawaterk says the intent does not exist (HTTP 422, documented)
     */
    public function transactionData(FawaterakV3Credentials $c, string $intentKey): ?array
    {
        try {
            $json = $this->send($c, 'POST', '/api/v3/getTransactionData', ['intent_key' => $intentKey], idempotent: true);
        } catch (FawaterakV3Exception $e) {
            if ($e->httpStatus === 422) {
                return null;
            }
            throw $e;
        }

        if (strtolower((string) ($json['status'] ?? '')) !== 'success' || ! is_array($json['data'] ?? null)) {
            throw new FawaterakV3Exception('Fawaterk returned an unexpected transaction response.');
        }

        return $json['data'];
    }

    /** @return list<string> allowed refund reasons */
    public function refundReasons(FawaterakV3Credentials $c): array
    {
        $json = $this->send($c, 'POST', '/api/v3/refund/refundReasons', ['lang' => 'en'], idempotent: true);

        return array_values(array_filter((array) ($json['data'] ?? []), 'is_string'));
    }

    /** Creates a refund request. NOT retried. The documented success body is only {"status":"success","message":"Refunded successfully"}. */
    public function createRefund(FawaterakV3Credentials $c, int $refundType, int $transactionId, string $reason, float $amount, ?string $comment = null): array
    {
        return $this->send($c, 'POST', '/api/v3/refund/create', array_filter([
            'refund_type' => (string) $refundType, 'refund_id' => $transactionId, 'reason' => $reason, 'refundable_amount' => $amount, 'comment' => $comment,
        ], fn ($v) => $v !== null), idempotent: false);
    }

    /** One page (10 per page) of refund requests. @return array<string, mixed> */
    public function refundIndex(FawaterakV3Credentials $c, int $page = 1): array
    {
        return $this->send($c, 'POST', '/api/v3/refund/index'.($page > 1 ? '?page='.$page : ''), [], idempotent: true);
    }

    /**
     * Structure of an unexpected answer, for diagnosis: key names, value types and a character-class outline of intent_key only.
     * No values are logged (payment_data can carry references, QR payloads or phone numbers).
     */
    private function responseShape(array $json): array
    {
        $types = fn ($v) => is_array($v) ? array_map(fn ($x) => get_debug_type($x), $v) : get_debug_type($v);
        $outline = function ($v): ?string {
            if (is_int($v) || is_float($v)) {
                return 'number('.strlen((string) $v).')';
            }
            if (! is_string($v)) {
                return $v === null ? null : get_debug_type($v);
            }

            // One pass, so a replacement is never replaced again: 9 = digit, a = lowercase letter, A = uppercase letter.
            return strlen($v).':'.preg_replace_callback('/[0-9a-zA-Z]/', fn ($m) => ctype_digit($m[0]) ? '9' : (ctype_lower($m[0]) ? 'a' : 'A'), mb_substr($v, 0, 64));
        };
        $data = $json['data'] ?? null;

        return [
            'status' => is_scalar($json['status'] ?? null) ? (string) $json['status'] : get_debug_type($json['status'] ?? null),
            'message' => is_string($json['message'] ?? null) ? mb_substr($json['message'], 0, 200) : null,
            'top_keys' => $types($json),
            'data_keys' => is_array($data) ? $types($data) : get_debug_type($data),
            'payment_data_keys' => is_array($data['payment_data'] ?? null) ? $types($data['payment_data']) : get_debug_type($data['payment_data'] ?? null),
            'intent_key_outline' => $outline(data_get($json, 'data.intent_key')),
        ];
    }

    // ------------------------------------------------------------------ transport

    /** @return array<string, mixed> decoded JSON of a 2xx answer */
    private function send(FawaterakV3Credentials $c, string $method, string $path, ?array $body, bool $idempotent): array
    {
        $response = null;
        for ($pass = 0; $pass < 2; $pass++) {
            $token = $this->accessToken($c, fresh: $pass === 1);
            $request = $this->http($c)->withToken($token);
            if ($idempotent) {
                $request = $request->retry(2, 250, fn ($e) => $e instanceof ConnectionException, throw: false);
            }

            try {
                $response = $method === 'GET' ? $request->get($path) : $request->post($path, $body ?? []);
            } catch (ConnectionException) {
                throw new FawaterakV3Exception('Fawaterk could not be reached (timeout / network). The result is unknown.');
            }

            if ($response->status() === 401 && $pass === 0) {
                Cache::forget('fawaterak:v3:token:'.$c->fingerprint()); // revoked / expired token: one fresh login, then give up

                continue;
            }
            break;
        }

        return $this->decode($response, $path);
    }

    private function decode(Response $response, string $path): array
    {
        $status = $response->status();
        $json = $response->json();

        if (! $response->successful()) {
            $message = is_array($json) ? $this->apiMessage($json) : '';
            Log::warning('Fawaterk v3 call failed.', ['path' => strtok($path, '?'), 'status' => $status]);
            throw new FawaterakV3Exception(match (true) {
                $status === 401 => 'Fawaterk rejected the access token (HTTP 401).',
                $status === 429 => 'Fawaterk is rate limiting requests (HTTP 429); try again later.',
                $status >= 500 => 'Fawaterk is temporarily unavailable (HTTP '.$status.').',
                default => 'Fawaterk refused the request (HTTP '.$status.')'.($message !== '' ? ': '.$message : '.'),
            }, $status, $status >= 400 && $status < 500 && $status !== 429 && $status !== 401);
        }

        if (! is_array($json)) {
            throw new FawaterakV3Exception('Fawaterk returned a response that is not JSON.', $status);
        }

        return $json;
    }

    private function http(FawaterakV3Credentials $c): PendingRequest
    {
        return Http::baseUrl($c->baseUrl)->connectTimeout(self::CONNECT_TIMEOUT)->timeout(self::TIMEOUT)
            ->acceptJson()->asJson();
    }

    private function assertUsable(FawaterakV3Credentials $c): void
    {
        if (! $c->isComplete()) {
            throw new FawaterakV3Exception('Fawaterk v3 is not configured: OAuth client ID, client secret and an https fawaterk.com API URL are required.', null, true);
        }
    }

    /** A short, single-line, secret-free message from an error body ("message" / validation messages). */
    private function apiMessage(array $json): string
    {
        $m = $json['message'] ?? $json['error_description'] ?? $json['error'] ?? '';
        if (is_array($m)) {
            $flat = [];
            array_walk_recursive($m, function ($v) use (&$flat) {
                if (is_scalar($v)) {
                    $flat[] = (string) $v;
                }
            });
            $m = implode(' | ', $flat);
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $m))), 0, 200);
    }

    private function isHttpsUrl(string $url): bool
    {
        $p = parse_url(trim($url));

        return $p && ($p['scheme'] ?? '') === 'https' && ! empty($p['host']) && ! isset($p['user']) && ! isset($p['pass']);
    }
}
