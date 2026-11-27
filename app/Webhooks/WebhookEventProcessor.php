<?php

namespace App\Webhooks;

use App\Channels\ConnectionResolver;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * What happens to a stored event:
 *  1. Step 3: it must be a WhatsApp Business Account notification.
 *  2. Step 4: link it to the channel connection(s) it was sent to; quarantine
 *     it if any part points to an unknown, inactive or mismatched number.
 * Step 5 adds parsing messages and statuses.
 */
class WebhookEventProcessor
{
    public function __construct(private ConnectionResolver $resolver) {}

    public function process(WebhookEvent $event): void
    {
        if ($event->provider === 'whatsapp' && ($event->payload['object'] ?? null) !== 'whatsapp_business_account') {
            throw new UnexpectedValueException('Not a WhatsApp Business Account notification.');
        }

        $result = $this->resolver->resolve($event);
        if ($result['problems'] !== []) {
            throw new QuarantineEvent($result['problems']);
        }

        DB::transaction(fn () => $event->connections()->sync(array_map(fn ($connection) => $connection->id, $result['connections'])));
    }
}
