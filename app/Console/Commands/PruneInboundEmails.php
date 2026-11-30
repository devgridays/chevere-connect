<?php

namespace App\Console\Commands;

use App\Channels\Email\InboundEmail;
use Illuminate\Console\Command;

/** Daily: removes email text kept longer than 7 days (D16) and old rejected records. */
class PruneInboundEmails extends Command
{
    protected $signature = 'connect:prune-inbound-emails';

    protected $description = 'Remove forwarded email text older than 7 days';

    public function handle(): int
    {
        $days = (int) config('services.inbound_email.text_retention_days');
        $expired = InboundEmail::query()->whereNotNull('content')->where('received_at', '<', now()->subDays($days))->get();
        foreach ($expired as $email) {
            $email->forceFill(['content' => null, 'content_cleared_at' => now(), 'next_attempt_at' => null,
                'status' => $email->status === InboundEmail::DELIVERED ? InboundEmail::DELIVERED : InboundEmail::EXPIRED])->save();
        }
        $rejected = InboundEmail::query()->where('status', InboundEmail::REJECTED)->where('received_at', '<', now()->subDays(30))->delete();
        $this->info("Texts removed: {$expired->count()}. Old rejected records deleted: {$rejected}.");

        return self::SUCCESS;
    }
}
