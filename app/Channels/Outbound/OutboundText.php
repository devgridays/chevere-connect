<?php

namespace App\Channels\Outbound;

/** A text to send through a channel connection to one recipient. */
final readonly class OutboundText
{
    public function __construct(
        public string $connectionExternalId,   // WhatsApp: sending phone number ID
        public string $recipientExternalId,    // WhatsApp: recipient wa_id
        public string $body,
    ) {}
}
