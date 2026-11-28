<?php

namespace App\Conversations;

use App\Channels\Outbound\MessageSender;
use App\Channels\Outbound\OutboundText;
use App\Channels\Outbound\SendResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Outgoing messages: persist the intent first, then deliver once.
 *
 * - queueText() stores a "pending" outbound message (encrypted body). With an
 *   idempotency key, asking twice returns the same message.
 * - deliver() claims a pending message under a row lock, sends it through the
 *   provider with that number's own token, and records accepted, failed or
 *   uncertain. Nothing is retried automatically.
 * - Free-form text needs the 24-hour service window, checked at both steps.
 */
class OutboundMessages
{
    public const WINDOW_HOURS = 24;

    public const MAX_TEXT = 4096;

    public function __construct(private MessageSender $sender) {}

    public function queueText(Conversation $conversation, string $body, ?string $idempotencyKey = null, bool $skipWindowCheck = false, string $origin = Message::ORIGIN_MANUAL): Message
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_TEXT) {
            throw new InvalidArgumentException('Text must be 1 to '.self::MAX_TEXT.' characters.');
        }
        if (! $skipWindowCheck && ! $this->withinWindow($conversation)) {
            throw new OutsideServiceWindow('The 24-hour window is closed: the person has not written in the last 24 hours.');
        }
        if ($idempotencyKey !== null) {
            $existing = Message::query()->where(['business_id' => $conversation->business_id, 'idempotency_key' => $idempotencyKey])->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return Message::create([
            'business_id' => $conversation->business_id,
            'conversation_id' => $conversation->id,
            'provider' => $conversation->channelConnection->provider,
            'idempotency_key' => $idempotencyKey,
            'direction' => Message::OUTBOUND,
            'origin' => $origin,
            'type' => 'text',
            'status' => Message::PENDING,
            'body' => $body,
            'sent_at' => now(),
        ]);
    }

    public function deliver(Message $message, bool $skipWindowCheck = false): Message
    {
        // Claim: only a pending message moves to "sending", exactly once.
        $claimed = DB::transaction(function () use ($message): bool {
            $row = Message::query()->lockForUpdate()->find($message->id);
            if ($row === null || $row->direction !== Message::OUTBOUND || $row->status !== Message::PENDING) {
                return false;
            }
            $row->forceFill(['status' => Message::SENDING, 'send_started_at' => now()])->save();

            return true;
        });
        $message->refresh();
        if (! $claimed) {
            return $message;
        }

        $conversation = $message->conversation()->with(['channelConnection.activeAccessToken', 'contact.identities'])->firstOrFail();
        $connection = $conversation->channelConnection;
        $token = $connection->activeAccessToken;
        $recipient = $conversation->contact->identities->firstWhere('provider', $connection->provider)?->external_id;

        $result = match (true) {
            ! $connection->is_active || ! $connection->business->is_active => SendResult::failed('inactive', 'The channel or business is inactive.'),
            $token === null || $token->isExpired() => SendResult::failed('no_token', 'No valid access token for this number. Register one with connect:setup-whatsapp-channel.'),
            $recipient === null => SendResult::failed('no_recipient', 'The contact has no WhatsApp identity.'),
            ! $skipWindowCheck && ! $this->withinWindow($conversation) => SendResult::failed('window_closed', 'The 24-hour window closed before sending.'),
            default => $this->sender->sendText(new OutboundText($connection->external_id, $recipient, $message->body), $token->secret),
        };

        $this->record($message, $result);
        Log::info('Outbound message delivery.', ['message_id' => $message->id, 'outcome' => $result->outcome, 'error_code' => $result->errorCode]);

        return $message->refresh();
    }

    public function withinWindow(Conversation $conversation): bool
    {
        return $conversation->last_inbound_at !== null && $conversation->last_inbound_at->greaterThan(now()->subHours(self::WINDOW_HOURS));
    }

    private function record(Message $message, SendResult $result): void
    {
        DB::transaction(function () use ($message, $result): void {
            $message->forceFill(match ($result->outcome) {
                SendResult::ACCEPTED => ['status' => Message::ACCEPTED, 'provider_message_id' => $result->providerMessageId, 'accepted_at' => now(), 'error_code' => null, 'error_detail' => null],
                SendResult::FAILED => ['status' => Message::FAILED, 'error_code' => $result->errorCode, 'error_detail' => $result->errorDetail],
                default => ['status' => Message::UNCERTAIN, 'error_code' => $result->errorCode, 'error_detail' => $result->errorDetail],
            })->save();
            if ($result->outcome === SendResult::ACCEPTED) {
                $message->conversation()->update(['last_message_at' => DB::raw('GREATEST(COALESCE(last_message_at, NOW()), NOW())'), 'updated_at' => now()]);
            }
        });
    }
}
