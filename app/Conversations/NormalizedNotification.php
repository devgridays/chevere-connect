<?php

namespace App\Conversations;

/** What a provider notification contained, after parsing. */
final readonly class NormalizedNotification
{
    /**
     * @param  list<IncomingMessage>  $messages
     * @param  list<StatusUpdate>  $statuses
     */
    public function __construct(
        public array $messages,
        public int $statusUpdates,      // number of delivery notifications found (valid or not)
        public int $skipped,            // messages without the fields we need (no sender, id or time)
        public array $statuses = [],    // valid delivery notifications (sent, delivered, read, failed)
    ) {}
}
