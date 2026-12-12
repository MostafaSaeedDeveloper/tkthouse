<?php

return [
    /*
    | Fake gateway: a local simulator used for automated tests and for dev/staging walkthroughs.
    | It can never be enabled in production, whatever the environment variable says.
    */
    'fake' => [
        'enabled' => env('APP_ENV') !== 'production' && (bool) env('PAYMENTS_FAKE_ENABLED', false),
    ],

    /*
    | Real gateways (Paymob, Fawaterak). Production: always on. Anywhere else (staging with a copy of production
    | data, whose payment methods still hold production credentials): OFF unless PAYMENTS_LIVE_GATEWAYS=true,
    | which must only be set together with sandbox credentials.
    */
    'live_gateways' => [
        'enabled' => filter_var(env('PAYMENTS_LIVE_GATEWAYS', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Where payment status is decided: always by asking the gateway server-to-server. Browser
    | redirects and callback bodies only tell us *which* transaction to look up.
    */
    'reconcile' => [
        'older_than_minutes' => 2,   // give the normal callback a moment first
        'max_age_hours' => 48,       // stop polling attempts older than this
    ],

    'fawaterak' => [
        // Official reference (fawaterak-api.readme.io, "Get Transaction Data"): GET {base}/getInvoiceData/{invoice_id}
        // with a Bearer token; the example response has data.invoice_id, data.total, data.currency, data.paid and
        // data.paid_at. The docs do NOT explain the meaning of `paid`, so production use is gated behind a real
        // sandbox run: set PAYMENTS_FAWATERAK_VERIFIED=true only after that.
        'invoice_status_path' => env('FAWATERAK_INVOICE_STATUS_PATH', 'getInvoiceData/{id}'),
        'verified' => filter_var(env('PAYMENTS_FAWATERAK_VERIFIED', false), FILTER_VALIDATE_BOOLEAN),
        // Fawaterk API v3 (official reference: https://app.fawaterk.com/documentation, OpenAPI 3.1.0 "Fawaterak API 3.0.0").
        // Fawaterk ends API v2 on this date (official notice in the v3 documentation: "API v2 will be deprecated on 1 Jan 2027"). From then on
        // NEW payments are always opened through v3, whatever the version setting says. Existing v2 attempts are still checked best-effort.
        // Fawaterk's notice: "API v2 will be deprecated on 1 Jan 2027." (app.fawaterk.com/documentation). It names NO time and NO timezone, so the
        // cut-off is taken as 00:00 on that date in the merchant's timezone (Africa/Cairo, UTC+2 in January) - the earliest plausible reading for an
        // Egyptian provider. From that instant no NEW payment may use v2, and nothing ever switches to v3 by itself (see FawaterakService::newPaymentPolicy).
        'v2_retirement_date' => env('FAWATERAK_V2_RETIREMENT_DATE', '2027-01-01'),
        'v2_retirement_timezone' => env('FAWATERAK_V2_RETIREMENT_TZ', 'Africa/Cairo'),
        // Emergency brake: false = Fawaterak is offered for NO new payment (existing attempts still reconcile; Paymob is untouched).
        'new_payments_enabled' => filter_var(env('FAWATERAK_NEW_PAYMENTS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        // Legacy (env-configured, no merchant account) setups only: v3 needs this explicit approval. Merchant accounts use the DB-backed readiness record.
        'v3_approved' => filter_var(env('FAWATERAK_V3_APPROVED', false), FILTER_VALIDATE_BOOLEAN),
        'v3' => [
            // Access tokens live a year (expires_in 31536000) but are cached for much less, so a revoked client stops working quickly.
            'token_cache_seconds' => (int) env('FAWATERAK_V3_TOKEN_CACHE_SECONDS', 3600),
            // The docs say a refund webhook is sent when a refund request is APPROVED but do not say that money has been returned.
            // Off (default): a signed approval is recorded as evidence and staff confirm the refund. Turn on only after a sandbox run
            // has shown that "approved" means the funds were returned.
            'refund_approval_completes' => filter_var(env('FAWATERAK_V3_REFUND_APPROVAL_COMPLETES', false), FILTER_VALIDATE_BOOLEAN),
        ],
        // Fawaterak publishes NO documented merchant-dashboard deep link to an invoice/transaction, so none is invented. Optionally set the
        // address of YOUR authenticated Fawaterak merchant dashboard (https only, no credentials or query) so staff can open it in one click
        // and paste the copied invoice id. Defaults to the merchant dashboard address given by the operator (https://app.fawaterk.com/); no .env change needed.
        'dashboard_url' => env('FAWATERAK_DASHBOARD_URL', 'https://app.fawaterk.com/'),
        // Optional: the address of ONE transaction page in your Fawaterak dashboard, copied from your browser while viewing an invoice, with
        // the invoice id replaced by {id} (e.g. https://<your-dashboard>/invoices/{id}). Used only when set; never guessed.
        'transaction_url' => env('FAWATERAK_TRANSACTION_URL'),
    ],

    /*
    | Provider refund APIs. OFF by default everywhere: real refund calls need this flag AND an account that an operator marked
    | "refunds verified" after the sandbox runbook. Non-production environments may use sandbox accounts without the flag only
    | for the fake provider.
    */
    'refunds' => [
        'live_api_enabled' => filter_var(env('PAYMENTS_REFUNDS_LIVE', false), FILTER_VALIDATE_BOOLEAN),
    ],

    'paymob' => [
        'hmac_secret' => env('PAYMOB_HMAC_SECRET'),
        // Always enforced in production; can be forced on elsewhere.
        'require_hmac' => filter_var(env('PAYMOB_REQUIRE_HMAC', false), FILTER_VALIDATE_BOOLEAN),
    ],
];
