<?php

namespace App\Console\Commands;

use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookInbox;
use Illuminate\Console\Command;

/**
 * After registering or activating a number, send quarantined events back
 * through processing. They are quarantined again if still unresolvable.
 */
class ReleaseQuarantinedEvents extends Command
{
    protected $signature = 'connect:release-quarantined {--id=* : Only these event IDs}';

    protected $description = 'Re-process quarantined webhook events';

    public function handle(WebhookInbox $inbox): int
    {
        $events = WebhookEvent::query()->where('status', WebhookEvent::QUARANTINED)
            ->when($this->option('id'), fn ($query, array $ids) => $query->whereIn('id', $ids))->orderBy('received_at')->get();

        foreach ($events as $event) {
            $event->forceFill(['status' => WebhookEvent::PENDING])->save();
            $inbox->dispatch($event);
        }
        $this->info("Released {$events->count()} quarantined event(s).");

        return self::SUCCESS;
    }
}
