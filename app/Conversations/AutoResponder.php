<?php

namespace App\Conversations;

use App\Channels\ChannelConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic replies (Step 7: static welcome; Step 9: remote agent).
 *
 * In "static" mode a new supported inbound message gets the number's welcome
 * text, at most once per conversation per cooldown. Duplicates are prevented
 * twice over: the conversation row is locked while deciding, and the reply's
 * idempotency key is tied to the inbound message that triggered it.
 */
class AutoResponder
{
    /** Inbound types that deserve an answer; reactions and unknown types do not. */
    private const ANSWERABLE = ['text', 'button', 'interactive', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts'];

    public function __construct(private OutboundMessages $outbound) {}

    /** @return Message|null the queued welcome, if one was created */
    public function afterInbound(ChannelConnection $connection, string $inboundMessageId, string $type): ?Message
    {
        if ($connection->response_mode !== ChannelConnection::MODE_STATIC || ! in_array($type, self::ANSWERABLE, true)) {
            return null;
        }

        $welcome = DB::transaction(function () use ($connection, $inboundMessageId): ?Message {
            $inbound = Message::query()->find($inboundMessageId);
            if ($inbound === null) {
                return null;
            }
            // Lock the conversation so two workers cannot both decide to welcome.
            $conversation = Conversation::query()->with('channelConnection')->lockForUpdate()->findOrFail($inbound->conversation_id);
            $recent = Message::query()->where('conversation_id', $conversation->id)->where('origin', Message::ORIGIN_AUTO_WELCOME)
                ->where('created_at', '>', now()->subHours((int) config('connect.auto_reply.welcome_cooldown_hours')))->exists();
            if ($recent || ! $this->outbound->withinWindow($conversation)) {
                return null;
            }

            return $this->outbound->queueText($conversation, (string) $connection->welcome_message,
                idempotencyKey: 'auto-welcome:'.$inbound->id, origin: Message::ORIGIN_AUTO_WELCOME);
        });

        if ($welcome !== null && $welcome->status === Message::PENDING) {
            SendOutboundMessage::dispatch($welcome->id)->afterCommit();
            Log::info('Automatic welcome queued.', ['message_id' => $welcome->id, 'conversation_id' => $welcome->conversation_id]);
        }

        return $welcome;
    }
}
