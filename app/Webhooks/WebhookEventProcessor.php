<?php

namespace App\Webhooks;

use UnexpectedValueException;

/**
 * What happens to a stored event. Step 3: check it is a WhatsApp Business
 * Account notification and accept it. Step 5 replaces this with parsing
 * entries, changes, messages and statuses.
 */
class WebhookEventProcessor
{
    public function process(WebhookEvent $event): void
    {
        $payload = $event->payload;
        if ($event->provider === 'whatsapp' && ($payload['object'] ?? null) !== 'whatsapp_business_account') {
            throw new UnexpectedValueException('Not a WhatsApp Business Account notification.');
        }
    }
}
