<?php

namespace App\Channels;

use App\Channels\WhatsApp\WhatsAppRouting;
use App\Webhooks\WebhookEvent;

/**
 * Decides which channel connection(s), and so which business(es), a stored
 * webhook event belongs to. Nothing is guessed: if any part of the event
 * points to an unknown, inactive or mismatched number, the whole event is
 * quarantined for review.
 */
class ConnectionResolver
{
    /**
     * @return array{connections: list<ChannelConnection>, problems: list<string>}
     */
    public function resolve(WebhookEvent $event): array
    {
        if ($event->provider !== ChannelConnection::WHATSAPP) {
            return ['connections' => [], 'problems' => ['unsupported provider']];
        }

        $targets = WhatsAppRouting::targets($event->payload);
        if ($targets === []) {
            return ['connections' => [], 'problems' => ['no entries or changes']];
        }

        $connections = [];
        $problems = [];
        foreach ($targets as $target) {
            if ($target['phone_number_id'] === null) {
                $problems[] = 'change without phone number id'.($target['field'] ? " ({$target['field']})" : '');

                continue;
            }
            $connection = ChannelConnection::query()->with('business')
                ->where('provider', ChannelConnection::WHATSAPP)->where('external_id', $target['phone_number_id'])->first();
            if ($connection === null) {
                $problems[] = "unknown phone number id {$target['phone_number_id']}";
            } elseif (! $connection->is_active || ! $connection->business->is_active) {
                $problems[] = "inactive connection for phone number id {$target['phone_number_id']}";
            } elseif ($target['waba_id'] !== $connection->account_id) {
                $problems[] = "WABA mismatch for phone number id {$target['phone_number_id']}";
            } else {
                $connections[$connection->id] = $connection;
            }
        }

        return ['connections' => array_values($connections), 'problems' => array_values(array_unique($problems))];
    }
}
