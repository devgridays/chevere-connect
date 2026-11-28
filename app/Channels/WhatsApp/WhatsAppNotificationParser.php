<?php

namespace App\Channels\WhatsApp;

use App\Conversations\IncomingMessage;
use App\Conversations\NormalizedNotification;
use App\Conversations\StatusUpdate;
use Carbon\CarbonImmutable;

/**
 * Turns a WhatsApp Business Account notification into IncomingMessage DTOs.
 * Reads every entry, change and message; counts status-only notifications;
 * keeps only documented fields per message type.
 */
final class WhatsAppNotificationParser
{
    /** Message types we understand and the documented fields kept for each. */
    private const CONTENT_FIELDS = [
        'text' => [],
        'image' => ['id', 'mime_type', 'sha256', 'caption'],
        'video' => ['id', 'mime_type', 'sha256', 'caption'],
        'audio' => ['id', 'mime_type', 'sha256', 'voice'],
        'document' => ['id', 'mime_type', 'sha256', 'caption', 'filename'],
        'sticker' => ['id', 'mime_type', 'sha256', 'animated'],
        'location' => ['latitude', 'longitude', 'name', 'address'],
        'reaction' => ['message_id', 'emoji'],
        'button' => ['payload', 'text'],
        'interactive' => ['type', 'button_reply', 'list_reply'],
        'contacts' => [],
    ];

    /** @param array<string, mixed> $payload */
    public function parse(array $payload): NormalizedNotification
    {
        $messages = [];
        $statusUpdates = [];
        $statuses = 0;
        $skipped = 0;

        foreach ($this->list($payload['entry'] ?? null) as $entry) {
            foreach ($this->list($entry['changes'] ?? null) as $change) {
                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $phoneNumberId = $this->id($value['metadata']['phone_number_id'] ?? null);
                $statuses += count($this->list($value['statuses'] ?? null));
                if ($phoneNumberId === null) {
                    continue;
                }
                foreach ($this->list($value['statuses'] ?? null) as $status) {
                    $update = $this->status($status, $phoneNumberId);
                    if ($update !== null) {
                        $statusUpdates[] = $update;
                    }
                }
                $names = [];
                foreach ($this->list($value['contacts'] ?? null) as $contact) {
                    $waId = $this->id($contact['wa_id'] ?? null);
                    $name = $contact['profile']['name'] ?? null;
                    if ($waId !== null && is_string($name) && trim($name) !== '') {
                        $names[$waId] = mb_substr(trim($name), 0, 120);
                    }
                }
                foreach ($this->list($value['messages'] ?? null) as $message) {
                    $incoming = $this->message($message, $phoneNumberId, $names);
                    $incoming === null ? $skipped++ : $messages[] = $incoming;
                }
            }
        }

        return new NormalizedNotification($messages, $statuses, $skipped, $statusUpdates);
    }

    /** @param array<string, mixed> $status */
    private function status(array $status, string $phoneNumberId): ?StatusUpdate
    {
        $id = is_string($status['id'] ?? null) && trim($status['id']) !== '' && strlen($status['id']) <= 128 ? $status['id'] : null;
        $state = $status['status'] ?? null;
        $timestamp = $status['timestamp'] ?? null;
        if ($id === null || ! in_array($state, ['sent', 'delivered', 'read', 'failed'], true)
            || ! (is_string($timestamp) || is_int($timestamp)) || ! ctype_digit((string) $timestamp)) {
            return null;
        }
        $error = is_array($status['errors'][0] ?? null) ? $status['errors'][0] : [];

        return new StatusUpdate(
            provider: 'whatsapp',
            connectionExternalId: $phoneNumberId,
            providerMessageId: $id,
            status: $state,
            at: CarbonImmutable::createFromTimestampUTC((int) $timestamp),
            errorCode: isset($error['code']) ? 'meta_'.mb_substr((string) $error['code'], 0, 27) : null,
            errorDetail: is_string($error['title'] ?? null) ? mb_substr($error['title'], 0, 255) : (is_string($error['message'] ?? null) ? mb_substr($error['message'], 0, 255) : null),
        );
    }

    /** @param array<string, mixed> $message @param array<string, string> $names */
    private function message(array $message, string $phoneNumberId, array $names): ?IncomingMessage
    {
        $from = $this->id($message['from'] ?? null);
        $id = is_string($message['id'] ?? null) && trim($message['id']) !== '' && strlen($message['id']) <= 128 ? $message['id'] : null;
        $timestamp = $message['timestamp'] ?? null;
        if ($from === null || $id === null || ! (is_string($timestamp) || is_int($timestamp)) || ! ctype_digit((string) $timestamp)) {
            return null;
        }

        $original = is_string($message['type'] ?? null) ? $message['type'] : 'unknown';
        $known = array_key_exists($original, self::CONTENT_FIELDS);
        $details = $known && is_array($message[$original] ?? null) ? $message[$original] : [];
        $content = $known ? array_intersect_key($details, array_flip(self::CONTENT_FIELDS[$original])) : ['original_type' => mb_substr($original, 0, 32)];
        if ($original === 'contacts') {
            $content = ['count' => count($this->list($message['contacts'] ?? null))];
        }
        if (is_array($message['context'] ?? null) && is_string($message['context']['id'] ?? null)) {
            $content['reply_to'] = $message['context']['id'];   // which earlier message this replies to
        }

        $body = match ($original) {
            'text' => is_string($details['body'] ?? null) ? $details['body'] : null,
            'button' => is_string($details['text'] ?? null) ? $details['text'] : null,
            'interactive' => $details['button_reply']['title'] ?? $details['list_reply']['title'] ?? null,
            default => null,
        };

        return new IncomingMessage(
            provider: 'whatsapp',
            connectionExternalId: $phoneNumberId,
            senderExternalId: $from,
            senderName: $names[$from] ?? null,
            providerMessageId: $id,
            type: $known ? $original : 'unsupported',
            body: is_string($body) ? $body : null,
            content: $content,
            sentAt: CarbonImmutable::createFromTimestampUTC((int) $timestamp),
        );
    }

    /** @return list<array<string, mixed>> */
    private function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    private function id(mixed $value): ?string
    {
        $id = is_int($value) ? (string) $value : $value;

        return is_string($id) && preg_match('/\A[0-9]{5,64}\z/', $id) ? $id : null;
    }
}
