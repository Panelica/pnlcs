<?php

return [
    // Operator's NIP (TIN) — the taxpayer whose invoices are sent. Shared by
    // all environments; certificates/keys are stored per environment.
    'nip' => null,

    // KSeF 2.0 environment: 'integration', 'demo' or 'prod'.
    //   - integration: anonymised test data, no legal effect.
    //   - demo:        pre-production, real auth (MCU), no legal effect.
    //   - prod:        production, real invoices.
    'environment' => 'integration',

    // Which paid invoices are submitted to KSeF:
    //   all      — every VAT invoice (also consumer invoices without NIP),
    //   business — only buyers whose client type is company,
    //   never    — keep eligible invoices pending for manual sending/deletion;
    //              importing purchase invoices still runs.
    // The default is 'all' because that is what every installation did before
    // this setting existed: an update must not silently stop sending the
    // consumer invoices a shop is sending today. An operator who wants the
    // narrower scope picks it themselves.
    'send_mode' => 'all',

    // KSeF 2.0 API endpoints (official hosts from the OpenAPI contract).
    'endpoints' => [
        'integration' => 'https://api-test.ksef.mf.gov.pl/v2',
        'demo' => 'https://api-demo.ksef.mf.gov.pl/v2',
        'prod' => 'https://api.ksef.mf.gov.pl/v2',
    ],

    // KSeF 2.0 QR verification (KOD I) hosts, from the official QR code
    // documentation. The old ksef.mf.gov.pl/web/verify links are rejected.
    'qr_endpoints' => [
        'integration' => 'https://qr-test.ksef.mf.gov.pl',
        'demo' => 'https://qr-demo.ksef.mf.gov.pl',
        'prod' => 'https://qr.ksef.mf.gov.pl',
    ],

    // Kept for backward compatibility. New installs store credentials under
    // <environment>_private_key / <environment>_private_key_passphrase /
    // <environment>_certificate in the addon settings store.
    'private_key' => null,
    'private_key_passphrase' => null,
    'certificate' => null,

    // HTTP tuning. KSeF allows 16 requests per minute, so requests are spaced
    // out by default and rate-limit (429) responses are retried with backoff.
    'http' => [
        'connect_timeout' => 10,
        'request_timeout' => 60,
        'request_interval_ms' => (int) env('KSEF_HTTP_REQUEST_INTERVAL_MS', 5000),
        'retry_times' => (int) env('KSEF_HTTP_RETRY_TIMES', 4),
        'retry_delay_seconds' => (int) env('KSEF_HTTP_RETRY_DELAY_SECONDS', 5),
        // Do not hold the import worker asleep for a long Retry-After; abort
        // the run and record a cooldown instead.
        'max_retry_delay_seconds' => (int) env('KSEF_HTTP_MAX_RETRY_DELAY_SECONDS', 120),
    ],

    'import' => [
        // Missing invoice XML is backfilled in controlled batches, outside the
        // metadata query, without repeating requests already made in this run.
        'backfill_per_run' => (int) env('KSEF_IMPORT_BACKFILL_PER_RUN', 200),
        // Optional CLI PHP path for the background import process; null lets
        // the launcher detect the system PHP CLI binary.
        'php_binary' => env('KSEF_IMPORT_PHP_BINARY'),
    ],

    // Only these invoice statuses are ever considered for KSeF submission.
    // Invoices are handed over once paid, so this is effectively ['paid'].
    'send_statuses' => ['paid'],
];
