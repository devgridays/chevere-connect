<?php

namespace App\Conversations;

use App\Channels\ChannelConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Automatic replies (Step 7: static welcome; after-hours reply; Step 9: remote agent).
 *
 * In "static" mode a new supported inbound message gets the number's welcome
 * text, at most once per conversation per cooldown. Outside the business's
 * hours its after-hours message (when set) is sent instead, in any mode. Duplicates are prevented
 * twice over: the conversation row is locked while deciding, and the reply's
 * idempotency key is tied to the inbound message that triggered it.
 */
class AutoResponder
{
    /** Inbound types that deserve an answer; reactions and unknown types do not. */
    private const ANSWERABLE = ['text', 'button', 'interactive', 'image', 'video', 'audio', 'document', 'sticker', 'location', 'contacts'];

    public function __construct(private OutboundMessages $outbound) {}

    /**
     * Outside business hours, the business's after-hours message (if it has one) is sent instead
     * of the welcome, in any reply mode. Inside hours, "static" mode sends the welcome.
     * Each kind goes out at most once per conversation per cooldown.
     *
     * @return Message|null the queued automatic reply, if one was created
     */
    public function afterInbound(ChannelConnection $connection, string $inboundMessageId, string $type): ?Message
    {
        if (! in_array($type, self::ANSWERABLE, true)) {
            return null;
        }
        $business = $connection->business;
        if ($business !== null && filled($business->after_hours_message) && ! $business->isOpen()) {
            [$origin, $text, $prefix] = [Message::ORIGIN_AUTO_AFTER_HOURS, (string) $business->after_hours_message, 'auto-after-hours:'];
        } elseif ($connection->response_mode === ChannelConnection::MODE_STATIC) {
            [$origin, $text, $prefix] = [Message::ORIGIN_AUTO_WELCOME, (string) $connection->welcome_message, 'auto-welcome:'];
        } else {
            return null;
        }

        $reply = DB::transaction(function () use ($inboundMessageId, $origin, $text, $prefix): ?Message {
            $inbound = Message::query()->find($inboundMessageId);
            if ($inbound === null) {
                return null;
            }
            // Lock the conversation so two workers cannot both decide to answer.
            $conversation = Conversation::query()->with('channelConnection')->lockForUpdate()->findOrFail($inbound->conversation_id);
            $recent = Message::query()->where('conversation_id', $conversation->id)->where('origin', $origin)
                ->where('created_at', '>', now()->subHours((int) config('connect.auto_reply.welcome_cooldown_hours')))->exists();
            if ($recent || ! $this->outbound->withinWindow($conversation)) {
                return null;
            }

            return $this->outbound->queueText($conversation, $text, idempotencyKey: $prefix.$inbound->id, origin: $origin);
        });

        if ($reply !== null && $reply->status === Message::PENDING) {
            SendOutboundMessage::dispatch($reply->id)->afterCommit();
            Log::info('Automatic reply queued.', ['message_id' => $reply->id, 'conversation_id' => $reply->conversation_id, 'origin' => $origin]);
        }

        return $reply;
    }
}
