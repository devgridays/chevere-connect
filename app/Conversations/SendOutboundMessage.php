<?php

namespace App\Conversations;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Delivers one pending outbound message. Never retried by the queue. */
class SendOutboundMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $messageId) {}

    public function handle(OutboundMessages $outbound): void
    {
        $message = Message::query()->find($this->messageId);
        if ($message !== null) {
            $outbound->deliver($message);
        }
    }
}
