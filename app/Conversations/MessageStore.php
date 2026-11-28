<?php

namespace App\Conversations;

use App\Channels\ChannelConnection;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Saves inbound messages once. Uniqueness lives in the database
 * (business + provider + provider message ID; business + provider + wa_id;
 * number + contact), and inserts use ON CONFLICT DO NOTHING, so replays and
 * concurrent workers end with exactly one row each.
 */
class MessageStore
{
    /** @return bool true when the message was new */
    public function storeInbound(ChannelConnection $connection, IncomingMessage $message, ?string $webhookEventId = null): bool
    {
        return $this->storeInboundMessage($connection, $message, $webhookEventId) !== null;
    }

    /** @return string|null the new message's id, or null when it was already stored */
    public function storeInboundMessage(ChannelConnection $connection, IncomingMessage $message, ?string $webhookEventId = null): ?string
    {
        if ($message->connectionExternalId !== $connection->external_id) {
            throw new RuntimeException('Message is for a different channel connection.');
        }

        return DB::transaction(function (Connection $db) use ($connection, $message, $webhookEventId): ?string {
            $businessId = $connection->business_id;
            $contactId = $this->contactFor($db, $businessId, $message->provider, $message->senderExternalId, $message->senderName);
            $conversationId = $this->conversationFor($db, $businessId, $connection->id, $contactId);
            $now = now();

            $messageId = strtolower((string) Str::ulid());
            $inserted = $db->table('messages')->insertOrIgnore([
                'id' => $messageId,
                'business_id' => $businessId,
                'conversation_id' => $conversationId,
                'provider' => $message->provider,
                'provider_message_id' => $message->providerMessageId,
                'direction' => Message::INBOUND,
                'type' => $message->type,
                'body' => $message->body === null ? null : Crypt::encryptString($message->body),
                'content' => $message->content === [] ? null : Crypt::encryptString(json_encode($message->content, JSON_THROW_ON_ERROR)),
                'sent_at' => $message->sentAt,
                'webhook_event_id' => $webhookEventId,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($inserted === 0) {
                return null; // already stored (replay, provider retry or a concurrent worker)
            }

            // Move "last inbound" forward only; an older message arriving late never moves it back.
            $db->update('UPDATE conversations SET last_inbound_at = GREATEST(COALESCE(last_inbound_at, ?), ?), last_message_at = GREATEST(COALESCE(last_message_at, ?), ?), updated_at = ? WHERE id = ?',
                [$message->sentAt, $message->sentAt, $message->sentAt, $message->sentAt, $now, $conversationId]);
            $db->update('UPDATE contacts SET last_inbound_at = GREATEST(COALESCE(last_inbound_at, ?), ?), updated_at = ? WHERE id = ?',
                [$message->sentAt, $message->sentAt, $now, $contactId]);

            return $messageId;
        });
    }

    /**
     * The conversation between a business number and a person (created if new),
     * e.g. to send the first message to someone. Same rules as inbound storage.
     */
    public function conversationWith(ChannelConnection $connection, string $externalId, ?string $name = null): Conversation
    {
        $id = DB::transaction(function (Connection $db) use ($connection, $externalId, $name): string {
            $contactId = $this->contactFor($db, $connection->business_id, $connection->provider, $externalId, $name);

            return $this->conversationFor($db, $connection->business_id, $connection->id, $contactId);
        });

        return Conversation::query()->findOrFail($id);
    }

    private function contactFor(Connection $db, string $businessId, string $provider, string $externalId, ?string $name): string
    {
        $key = ['business_id' => $businessId, 'provider' => $provider, 'external_id' => $externalId];
        $identity = $db->table('contact_identities')->where($key)->first(['contact_id', 'profile_name']);

        if ($identity === null) {
            // Create contact + identity together; if another worker won the race, drop ours and use theirs.
            $contactId = strtolower((string) Str::ulid());
            try {
                $db->transaction(function () use ($db, $businessId, $name, $key, $contactId): void {
                    $now = now();
                    $db->table('contacts')->insert(['id' => $contactId, 'business_id' => $businessId, 'display_name' => $name, 'created_at' => $now, 'updated_at' => $now]);
                    if ($db->table('contact_identities')->insertOrIgnore($key + ['id' => strtolower((string) Str::ulid()), 'contact_id' => $contactId, 'profile_name' => $name, 'created_at' => $now, 'updated_at' => $now]) === 0) {
                        throw new LostRace; // rolls back our contact (savepoint)
                    }
                });

                return $contactId;
            } catch (LostRace) {
                return $db->table('contact_identities')->where($key)->value('contact_id');
            }
        }

        if ($name !== null && $identity->profile_name !== $name) {
            $db->table('contact_identities')->where($key)->update(['profile_name' => $name, 'updated_at' => now()]);
        }

        return $identity->contact_id;
    }

    private function conversationFor(Connection $db, string $businessId, string $connectionId, string $contactId): string
    {
        $now = now();
        $db->table('conversations')->insertOrIgnore(['id' => strtolower((string) Str::ulid()), 'business_id' => $businessId, 'channel_connection_id' => $connectionId,
            'contact_id' => $contactId, 'status' => 'open', 'created_at' => $now, 'updated_at' => $now]);

        return $db->table('conversations')->where(['channel_connection_id' => $connectionId, 'contact_id' => $contactId])->value('id');
    }
}
