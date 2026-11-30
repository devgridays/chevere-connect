<?php

namespace App\Webhooks;

use App\Channels\ConnectionResolver;
use App\Channels\Email\InboundEmailProcessor;
use App\Channels\WhatsApp\WhatsAppNotificationParser;
use App\Conversations\AutoResponder;
use App\Conversations\MessageStore;
use App\Conversations\StatusTracker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

/**
 * What happens to a stored event:
 *  1. Step 3: it must be a WhatsApp Business Account notification.
 *  2. Step 4: link it to the channel connection(s) it was sent to; quarantine
 *     it if any part points to an unknown, inactive or mismatched number.
 *  3. Step 5: normalize and save each message once.
 *  4. Step 7: automatic welcome for new messages (static mode) and delivery
 *     statuses (sent, delivered, read, failed) on our outbound messages.
 */
class WebhookEventProcessor
{
    public function __construct(private ConnectionResolver $resolver, private WhatsAppNotificationParser $parser, private MessageStore $messages, private AutoResponder $responder, private StatusTracker $statuses, private InboundEmailProcessor $inboundEmail) {}

    public function process(WebhookEvent $event): void
    {
        // Forwarded emails (chevere-agents Step 6) have their own processor.
        if ($event->provider === 'resend_inbound') {
            $this->inboundEmail->process($event);

            return;
        }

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
        $welcomes = 0;
        foreach ($notification->messages as $message) {
            $connection = $byExternalId[$message->connectionExternalId];
            $newId = $this->messages->storeInboundMessage($connection, $message, $event->id);
            if ($newId !== null) {
                $stored++;
                // Step 7: only a message seen for the first time can trigger an automatic reply.
                $welcomes += $this->responder->afterInbound($connection, $newId, $message->type) !== null ? 1 : 0;
            }
        }
        $statusChanges = 0;
        foreach ($notification->statuses as $status) {
            $statusChanges += $this->statuses->apply($byExternalId[$status->connectionExternalId], $status) ? 1 : 0;
        }
        Log::info('Webhook event processed.', ['webhook_event_id' => $event->id, 'messages' => count($notification->messages), 'new_messages' => $stored,
            'status_updates' => $notification->statusUpdates, 'status_changes' => $statusChanges, 'welcomes' => $welcomes, 'skipped' => $notification->skipped]);
    }
}
