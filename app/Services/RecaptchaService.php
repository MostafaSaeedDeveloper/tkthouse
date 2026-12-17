<?php

namespace App\Services;

use App\Integrations\IntegrationManager;
use Illuminate\Support\Facades\Http;

/** Google reCAPTCHA v2 (checkbox). Active only when an enabled, verified "recaptcha" integration account exists. */
class RecaptchaService
{
    public function siteKey(): ?string
    {
        $account = IntegrationManager::runtimeAccount('recaptcha');

        return $account ? (string) $account->field('site_key') ?: null : null;
    }

    public function enabled(): bool
    {
        return $this->siteKey() !== null;
    }

    public function verify(?string $token, ?string $ip = null): bool
    {
        $account = IntegrationManager::runtimeAccount('recaptcha');
        if (! $account) {
            return true; // not configured => no captcha
        }
        if (blank($token)) {
            return false;
        }

        try {
            return (bool) Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => $account->secret('secret_key'),
                'response' => $token,
                'remoteip' => $ip,
            ])->json('success', false);
        } catch (\Throwable) {
            return false;
        }
    }
}
