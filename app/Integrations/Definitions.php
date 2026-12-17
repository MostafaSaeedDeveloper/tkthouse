<?php

namespace App\Integrations;

/** Static description of each integration: which fields exist and which of them are secret. */
final class Definitions
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        $all = self::definitions();
        if (! \App\Support\PaymentEnvironment::fakeGatewayAllowed()) {
            unset($all['fake']); // the simulator provider exists only where the fake gateway may run (never production)
        }

        return $all;
    }

    private static function definitions(): array
    {
        return [
            'fake' => [
                'label' => 'Fake gateway (test only)', 'icon' => 'fa-flask', 'kind' => 'payment',
                'fields' => [['name' => 'supported_methods', 'label' => 'Payment methods this account may take', 'secret' => false, 'type' => 'methods']],
            ],
            'paymob' => [
                'label' => 'Paymob', 'icon' => 'fa-credit-card', 'kind' => 'payment',
                'fields' => [
                    ['name' => 'api_key', 'label' => 'API key', 'secret' => true, 'required' => true],
                    ['name' => 'secret_key', 'label' => 'Secret key', 'secret' => true],
                    ['name' => 'hmac_secret', 'label' => 'HMAC secret (callback signature)', 'secret' => true, 'required' => true],
                    ['name' => 'public_key', 'label' => 'Public key', 'secret' => false],
                    ['name' => 'iframe_id', 'label' => 'Iframe ID', 'secret' => false, 'required' => true],
                    ['name' => 'integration_card', 'label' => 'Card integration ID', 'secret' => false],
                    ['name' => 'integration_wallet', 'label' => 'Wallet integration ID', 'secret' => false],
                    ['name' => 'integration_apple_pay', 'label' => 'Apple Pay integration ID', 'secret' => false],
                    ['name' => 'supported_methods', 'label' => 'Payment methods this account may take', 'secret' => false, 'type' => 'methods'],
                ],
            ],
            'fawaterak' => [
                'label' => 'Fawaterak', 'icon' => 'fa-file-invoice-dollar', 'kind' => 'payment',
                'fields' => [
                    ['name' => 'api_key', 'label' => 'API key (v2 Bearer token; v3 webhook signing key unless a separate one is set below)', 'secret' => true, 'required' => true],
                    ['name' => 'vendor_key', 'label' => 'Vendor key (v2 webhook hash verification only)', 'secret' => true],
                    ['name' => 'v3_webhook_key', 'label' => 'v3 webhook signing key (vendor API key)', 'secret' => true, 'hint' => 'Optional. Fawaterk signs every v3 webhook with HMAC-SHA256 keyed by "your vendor API key". Leave blank to use the API key above. Exactly one key is ever tried. Confirmed only by the first validly signed sandbox webhook.'],
                    ['name' => 'api_version', 'label' => 'API version for NEW payments (v2 or v3)', 'secret' => false, 'default' => 'v2', 'hint' => 'Existing payments always keep the version they were opened with. v3 is used for NEW payments only after it is selected here AND explicitly approved on the v3 readiness panel; v2 is retired on 1 Jan 2027 and nothing switches automatically.'],
                    ['name' => 'client_id', 'label' => 'v3 OAuth client ID', 'secret' => false, 'hint' => 'Fawaterk dashboard → Integrations → OAuth client credentials.'],
                    ['name' => 'client_secret', 'label' => 'v3 OAuth client secret', 'secret' => true],
                    ['name' => 'api_url', 'label' => 'API base URL', 'secret' => false, 'default' => 'https://app.fawaterk.com/api/v2', 'hint' => 'v2 base URL. For v3 only the host is used (https://app.fawaterk.com, or https://staging.fawaterk.com for the sandbox).'],
                    ['name' => 'v3_provider_card', 'label' => 'v3 card payment_method_id (optional)', 'secret' => false, 'hint' => 'From the v3 method list only. v2 provider keys are never reused for v3; blank = Fawaterk hosted checkout.'],
                    ['name' => 'v3_provider_wallet', 'label' => 'v3 wallet payment_method_id (optional)', 'secret' => false],
                    ['name' => 'v3_provider_apple_pay', 'label' => 'v3 Apple Pay payment_method_id (optional)', 'secret' => false],
                    ['name' => 'provider_card', 'label' => 'Card provider key (v2)', 'secret' => false],
                    ['name' => 'provider_wallet', 'label' => 'Wallet provider key', 'secret' => false],
                    ['name' => 'provider_apple_pay', 'label' => 'Apple Pay provider key', 'secret' => false],
                    ['name' => 'supported_methods', 'label' => 'Payment methods this account may take', 'secret' => false, 'type' => 'methods'],
                ],
            ],
            'ultramsg' => [
                'label' => 'UltraMsg / WhatsApp', 'icon' => 'fa-whatsapp', 'kind' => 'messaging',
                'fields' => [
                    ['name' => 'instance_id', 'label' => 'Instance ID', 'secret' => false, 'required' => true],
                    ['name' => 'token', 'label' => 'Token', 'secret' => true, 'required' => true],
                    ['name' => 'base_url', 'label' => 'API base URL', 'secret' => false, 'default' => 'https://api.ultramsg.com'],
                ],
            ],
            'recaptcha' => [
                'label' => 'Google reCAPTCHA (spam protection)', 'icon' => 'fa-shield-halved', 'kind' => 'messaging',
                'fields' => [
                    ['name' => 'site_key', 'label' => 'Site key', 'secret' => false, 'required' => true, 'hint' => 'reCAPTCHA v2 "I\'m not a robot" checkbox key from google.com/recaptcha/admin. Shown on the public contact form.'],
                    ['name' => 'secret_key', 'label' => 'Secret key', 'secret' => true, 'required' => true],
                ],
            ],
            'email' => [
                'label' => 'E-mail delivery (SMTP)', 'icon' => 'fa-envelope', 'kind' => 'messaging',
                'fields' => [
                    ['name' => 'host', 'label' => 'SMTP host', 'secret' => false, 'required' => true, 'group' => 'Server', 'hint' => 'e.g. smtp.mailgun.org'],
                    ['name' => 'port', 'label' => 'Port', 'secret' => false, 'required' => true, 'default' => '587'],
                    ['name' => 'encryption', 'label' => 'Encryption (tls / ssl / none)', 'secret' => false, 'default' => 'tls', 'hint' => '587 uses tls, 465 uses ssl.'],
                    ['name' => 'username', 'label' => 'Username', 'secret' => false, 'group' => 'Login'],
                    ['name' => 'password', 'label' => 'Password', 'secret' => true],
                    ['name' => 'from_address', 'label' => 'From address', 'secret' => false, 'required' => true, 'group' => 'Sender', 'hint' => 'Must be allowed by your SMTP provider.'],
                    ['name' => 'from_name', 'label' => 'From name', 'secret' => false, 'hint' => 'Shown to the recipient as the sender name.'],
                ],
            ],
        ];
    }

    public static function get(string $provider): ?array
    {
        return self::all()[$provider] ?? self::definitions()[$provider] ?? null; // archived fake accounts stay readable
    }

    public static function isSecret(string $provider, string $field): bool
    {
        foreach (self::get($provider)['fields'] ?? [] as $f) {
            if ($f['name'] === $field) {
                return (bool) $f['secret'];
            }
        }

        return false;
    }

    /** @return list<string> required field names that are empty */
    public static function missing(string $provider, array $config, array $secrets): array
    {
        $missing = [];
        foreach (self::get($provider)['fields'] ?? [] as $f) {
            if (! empty($f['required']) && blank($f['secret'] ? ($secrets[$f['name']] ?? null) : ($config[$f['name']] ?? null))) {
                $missing[] = $f['name'];
            }
        }

        return $missing;
    }
}
