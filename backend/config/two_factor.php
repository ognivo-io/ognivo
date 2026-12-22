<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Pending Login Challenge TTL (seconds)
    |--------------------------------------------------------------------------
    */
    'challenge_ttl_seconds' => (int) env('TWO_FACTOR_CHALLENGE_TTL_SECONDS', 600),

    /*
    |--------------------------------------------------------------------------
    | Email Verification Code TTL (seconds)
    |--------------------------------------------------------------------------
    */
    'email_code_ttl_seconds' => (int) env('TWO_FACTOR_EMAIL_CODE_TTL_SECONDS', 600),

    /*
    |--------------------------------------------------------------------------
    | Maximum Verification Attempts per Email Code / Login Challenge
    |--------------------------------------------------------------------------
    */
    'email_max_attempts' => (int) env('TWO_FACTOR_EMAIL_MAX_ATTEMPTS', 5),

    /*
    |--------------------------------------------------------------------------
    | Minimum Resend Cooldown for Email Codes (seconds)
    |--------------------------------------------------------------------------
    */
    'email_resend_cooldown_seconds' => (int) env('TWO_FACTOR_EMAIL_RESEND_COOLDOWN_SECONDS', 60),

    /*
    |--------------------------------------------------------------------------
    | TOTP Verification Window (RFC 6238 steps of 30s on each side)
    |--------------------------------------------------------------------------
    */
    'totp_window' => (int) env('TWO_FACTOR_TOTP_WINDOW', 1),

    /*
    |--------------------------------------------------------------------------
    | Recovery Codes Count per Batch
    |--------------------------------------------------------------------------
    */
    'recovery_codes_count' => (int) env('TWO_FACTOR_RECOVERY_CODES_COUNT', 8),

    /*
    |--------------------------------------------------------------------------
    | Synchronous SMTP Socket Timeout (seconds)
    |--------------------------------------------------------------------------
    */
    'smtp_timeout_seconds' => (int) env('TWO_FACTOR_SMTP_TIMEOUT_SECONDS', 10),
];
