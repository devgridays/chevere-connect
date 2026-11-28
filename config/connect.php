<?php

return [
    'auto_reply' => [
        // A conversation gets at most one automatic welcome in this many hours.
        'welcome_cooldown_hours' => (int) env('CONNECT_WELCOME_COOLDOWN_HOURS', 24),
    ],

    'outbound_recovery' => [
        // Pending outbound messages older than this are handed to a worker again.
        'pending_after_seconds' => 60,
        // Messages stuck in "sending" this long become "uncertain" (never resent automatically).
        'sending_stuck_after_minutes' => 10,
    ],
];
