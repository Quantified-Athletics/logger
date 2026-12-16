<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Athlete Comment UUID Namespace
    |--------------------------------------------------------------------------
    |
    | An athlete's feedback with text on a Prism workout is kept as one Prism
    | comment (#181). Its uuid is a UUID v5 of
    | "athlete-feedback:{device_id}:{date}:{track}" under this namespace, so the
    | same feedback always maps to the same comment. Fixed: changing it would
    | give every athlete comment a second copy.
    |
    */

    'comment_uuid_namespace' => '0e3b37c0-59e5-4722-bb34-85cfa7c5b236',

    /*
    |--------------------------------------------------------------------------
    | Feedback Email
    |--------------------------------------------------------------------------
    |
    | Each feedback save that leaves feedback queues one email (#186), sent after
    | `delay_seconds` only if the feedback hasn't changed since (a newer save's
    | email sends instead). `to` is a comma-separated list of addresses. Off, or
    | with no recipient, nothing is queued. A delay of 0 sends on the next queue
    | run, for local checks.
    |
    */

    'email' => [
        'enabled' => (bool) env('ATHLETE_FEEDBACK_EMAIL_ENABLED', false),
        'to' => (string) env('ATHLETE_FEEDBACK_EMAIL_TO', ''),
        'delay_seconds' => (int) env('ATHLETE_FEEDBACK_EMAIL_DELAY_SECONDS', 120),
    ],

];
