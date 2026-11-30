<?php

namespace App\Console\Commands;

use App\Channels\Email\DeliverInboundEmail;
use App\Channels\Email\InboundEmail;
use Illuminate\Console\Command;

/** Every minute: hands due forwarded emails to Agents (new, retries, and those waiting for Agents to be set up). */
class DeliverInboundEmails extends Command
{
    protected $signature = 'connect:deliver-inbound-emails';

    protected $description = 'Send due forwarded emails to Chévere IA Agents';

    public function handle(): int
    {
        $due = InboundEmail::query()->whereIn('status', [InboundEmail::PENDING, InboundEmail::WAITING])->whereNotNull('content')
            ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit(200)->pluck('id');
        foreach ($due as $id) {
            DeliverInboundEmail::dispatch($id);
        }
        $this->info("Queued {$due->count()} forwarded email(s).");

        return self::SUCCESS;
    }
}
