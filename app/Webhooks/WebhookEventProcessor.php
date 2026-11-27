<?php

namespace App\Webhooks;

use App\Channels\ConnectionResolver;
use App\Channels\WhatsApp\WhatsAppNotificationParser;
use App\Conversations\MessageStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * What happens to a stored event:
 *  1. Step 3: it must be a WhatsApp Business Account notification.
 *  2. Step 4: link it to the channel connection(s) it was sent to; quarantine
 *     it if any part points to an unknown, inactive or mismatched number.
 *  3. Step 5: normalize and save each message once (statuses are counted;
 *     they are tracked in Step 7).
 */
class WebhookEventProcessor
{
    public function __construct(private ConnectionResolver $resolver, private WhatsAppNotificationParser $parser, private MessageStore $messages) {}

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

        // Step 5: save each message once, under the business that owns the receiving number.
        $byExternalId = [];
        foreach ($result['connections'] as $connection) {
            $byExternalId[$connection->external_id] = $connection;
        }
        $notification = $this->parser->parse($event->payload);
        $stored = 0;
        foreach ($notification->messages as $message) {
            $stored += $this->messages->storeInbound($byExternalId[$message->connectionExternalId], $message, $event->id) ? 1 : 0;
        }
        Log::info('Webhook event processed.', ['webhook_event_id' => $event->id, 'messages' => count($notification->messages), 'new_messages' => $stored,
            'status_updates' => $notification->statusUpdates, 'skipped' => $notification->skipped]);
    }
}
