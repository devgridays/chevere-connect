<?php

namespace App\Console\Commands;

use App\Conversations\Message;
use App\Conversations\SendOutboundMessage;
use Illuminate\Console\Command;

/**
 * Every minute: hand pending outbound messages that never reached a worker to
 * the queue again, and mark messages stuck in "sending" as "uncertain" (they
 * may have gone out, so they are never resent automatically).
 */
class RecoverOutboundMessages extends Command
{
    protected $signature = 'connect:recover-outbound-messages';

    protected $description = 'Re-dispatch pending outbound messages; mark stuck sends as uncertain';

    public function handle(): int
    {
        $settings = config('connect.outbound_recovery');

        $pending = Message::query()->where('direction', Message::OUTBOUND)->where('status', Message::PENDING)
            ->where('created_at', '<', now()->subSeconds($settings['pending_after_seconds']))->orderBy('created_at')->limit(100)->pluck('id');
        foreach ($pending as $id) {
            SendOutboundMessage::dispatch($id);
        }

        $stuck = Message::query()->where('direction', Message::OUTBOUND)->where('status', Message::SENDING)
            ->where('send_started_at', '<', now()->subMinutes($settings['sending_stuck_after_minutes']))
            ->update(['status' => Message::UNCERTAIN, 'error_code' => 'stuck', 'error_detail' => 'Sending did not finish; it may or may not have been sent. Check before resending.', 'updated_at' => now()]);

        $this->info("Re-dispatched {$pending->count()} pending message(s); marked {$stuck} stuck message(s) as uncertain.");

        return self::SUCCESS;
    }
}
