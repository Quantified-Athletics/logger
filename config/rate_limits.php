<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Rate Limits
    |--------------------------------------------------------------------------
    |
    | Single source of truth for the application's named rate limiters. The
    | limiters themselves are registered in App\Providers\AppServiceProvider
    | from these values; keep thresholds here rather than hardcoded in code.
    |
    | For each limiter, `per_minute` is the burst cap and `per_hour` (optional)
    | is a looser sustained cap that catches slow, paced abuse staying under
    | the per-minute limit. A `null` window is not enforced.
    |
    */

    // Web + Sync registration. Keyed per IP. Slows mass account creation.
    'register' => [
        'per_minute' => 2,
        'per_hour' => 5,
    ],

    // Web + Sync login. Keyed per email + IP so a shared NAT IP or a single
    // struggling user is not locked out by unrelated traffic, while an attacker
    // spreading across many emails is still caught per email.
    'login' => [
        'per_minute' => 2,
        'per_hour' => 20,
    ],

    // Unauthenticated email-check endpoint. Keyed per IP. The hourly cap targets
    // slow, patient account-enumeration scraping.
    'email_check' => [
        'per_minute' => 5,
        'per_hour' => 30,
    ],

    // Connection-token redemption. Keyed per authenticated user. Makes the
    // 6-digit code infeasible to brute-force within its 1-hour validity.
    'connection_attempts' => [
        'per_minute' => 10,
        'per_hour' => null,
    ],

    // Sync API general throttles. Per athlete, across all their devices: one Athlete reload or window focus
    // makes about 4 requests, so 10/min was hit in ordinary two-device use and delayed saves and removals
    // by 30-60 s. 60/min leaves normal use well clear while still capping a runaway client.
    'sync_per_user' => [
        'per_minute' => 60,
        'per_hour' => null,
    ],

    // All athletes together (keyed by nothing). At 60/min a few athletes with two devices each already hit it;
    // 600/min keeps a busy class clear while still capping a flood.
    'sync_global' => [
        'per_minute' => 600,
        'per_hour' => null,
    ],

    'sync_batch' => [
        'per_minute' => 10,
        'per_hour' => null,
    ],

    // Keyed on device id — shared gym WiFi would collapse ~800 members into one IP bucket
    'telemetry' => [
        'per_minute' => 30,
        'per_hour' => null,
    ],

    // Athlete feedback (`POST /feedback`, #179), anonymous athletes included. Keyed on device id, falling back to
    // IP, like telemetry, but in its own bucket: a day's feedback is a handful of sends.
    'feedback' => [
        'per_minute' => 20,
        'per_hour' => null,
    ],

    // Unauthenticated gym track-program read. Keyed on device id, falling back to IP: athletes at a
    // gym share one IP, so an IP key would block them.
    'track_programs' => [
        'per_minute' => 30,
        'per_hour' => 600,
    ],

    // Unauthenticated standard-library pull. Keyed on device id, falling back to IP, like track_programs.
    'library' => [
        'per_minute' => 30,
        'per_hour' => 600,
    ],

    // Unauthenticated gym display read (a TV polling a gym's programs). Keyed on device id, falling back to
    // IP, like track_programs.
    'prism_display' => [
        'per_minute' => 10,
        'per_hour' => 300,
    ],

    // Prism write endpoints. Generous write ceiling; cheap keyed upserts. Keyed per user.
    'prism_write' => [
        'per_minute' => 120,
        'per_hour' => null,
    ],

    // Prism delta-pull poll (~5s poll = ~12/min per tab; 60 gives headroom for multiple tabs). Keyed per user. Used by M3 /changes.
    'prism_poll' => [
        'per_minute' => 60,
        'per_hour' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Breeze Login Failure Lockout
    |--------------------------------------------------------------------------
    |
    | Breeze's LoginRequest enforces its own lockout that counts only FAILED
    | login attempts (per email + IP) and clears on success. This is a distinct
    | anti-brute-force control from the `login` route limiter above, which caps
    | all requests. `max_attempts` is the number of failures before lockout.
    |
    */
    'login_failures' => [
        'max_attempts' => 5,
    ],

];
