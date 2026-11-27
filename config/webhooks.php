<?php

return [
    /*
    | How long webhook payloads are kept (they contain phone numbers and
    | message text). Pruned daily by `php artisan model:prune`.
    */
    'retention' => [
        'processed_days' => (int) env('WEBHOOK_RETENTION_PROCESSED_DAYS', 30),
        'failed_days' => (int) env('WEBHOOK_RETENTION_FAILED_DAYS', 90),
    ],

    /*
    | Recovery: events never handed to a worker, or stuck "processing", are
    | re-dispatched by `connect:recover-webhook-events` (every minute).
    */
    'recovery' => [
        'undispatched_after_seconds' => 60,
        'stuck_processing_after_minutes' => 10,
        'max_attempts' => 5,
    ],

    /* Largest webhook body accepted, in bytes. Meta payloads are a few KB. */
    'max_body_bytes' => 1024 * 1024,
];
