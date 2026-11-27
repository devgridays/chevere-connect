<?php

namespace App\Conversations;

/** What a provider notification contained, after parsing. */
final readonly class NormalizedNotification
{
    /** @param list<IncomingMessage> $messages */
    public function __construct(
        public array $messages,
        public int $statusUpdates,      // delivery/read/failed notifications (handled in Step 7)
        public int $skipped,            // messages without the fields we need (no sender, id or time)
    ) {}
}
