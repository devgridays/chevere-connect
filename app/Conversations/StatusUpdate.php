<?php

namespace App\Conversations;

use Carbon\CarbonImmutable;

/** A delivery notification for a message we sent (sent, delivered, read, failed). */
final readonly class StatusUpdate
{
    public function __construct(
        public string $provider,
        public string $connectionExternalId,
        public string $providerMessageId,
        public string $status,
        public CarbonImmutable $at,
        public ?string $errorCode = null,
        public ?string $errorDetail = null,
    ) {}
}
