<?php

namespace App\Console\Commands;

use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookInbox;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Re-dispatches inbox events that never reached a worker, got stuck while
 * processing, or failed with attempts left. Scheduled every minute.
 */
class RecoverWebhookEvents extends Command
{
    protected $signature = 'connect:recover-webhook-events';

    protected $description = 'Re-dispatch webhook events that were not processed';

    public function handle(WebhookInbox $inbox): int
    {
        $recovery = config('webhooks.recovery');
        $events = WebhookEvent::query()
            ->where('attempts', '<', $recovery['max_attempts'])
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $q) => $q->where('status', WebhookEvent::PENDING)
                    ->where(fn (Builder $w) => $w->whereNull('dispatched_at')->orWhere('dispatched_at', '<', now()->subSeconds($recovery['undispatched_after_seconds']))))
                ->orWhere(fn (Builder $q) => $q->where('status', WebhookEvent::PROCESSING)->where('processing_started_at', '<', now()->subMinutes($recovery['stuck_processing_after_minutes'])))
                ->orWhere('status', WebhookEvent::FAILED))
            ->orderBy('received_at')->limit(100)->get();

        foreach ($events as $event) {
            if ($event->status === WebhookEvent::PROCESSING) {
                $event->forceFill(['status' => WebhookEvent::PENDING])->save();
            }
            $inbox->dispatch($event);
        }
        $this->info("Re-dispatched {$events->count()} webhook event(s).");

        return self::SUCCESS;
    }
}
