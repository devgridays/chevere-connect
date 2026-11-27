<?php

namespace App\Conversations;

use Carbon\CarbonImmutable;

/**
 * One inbound message, normalized from a provider notification.
 * Only documented fields are kept; anything else from the provider is dropped.
 */
final readonly class IncomingMessage
{
    /** @param array<string, mixed> $content type specific details (media id, caption, location…) */
    public function __construct(
        public string $provider,
        public string $connectionExternalId,   // WhatsApp: receiving phone number ID
        public string $senderExternalId,       // WhatsApp: wa_id of the person writing
        public ?string $senderName,
        public string $providerMessageId,      // WhatsApp: wamid
        public string $type,                   // text, image, …, or "unsupported"
        public ?string $body,                  // text the person wrote (text, caption-less replies, button text)
        public array $content,
        public CarbonImmutable $sentAt,
    ) {}
}
