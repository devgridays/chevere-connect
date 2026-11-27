<?php

namespace App\Webhooks;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Processes one inbox event. The processor links it to its business (Step 4);
 * normalizing messages arrives in Step 5 (WebhookEventProcessor).
 */
class ProcessWebhookEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1; // retries are handled by the recovery command, with its own limit

    public function __construct(public string $eventId) {}

    public function handle(WebhookEventProcessor $processor): void
    {
        // Claim atomically so two workers never process the same event.
        $event = DB::transaction(function (): ?WebhookEvent {
            $event = WebhookEvent::query()->lockForUpdate()->find($this->eventId);
            if ($event === null || ! in_array($event->status, [WebhookEvent::PENDING, WebhookEvent::FAILED], true)) {
                return null;
            }
            $event->forceFill(['status' => WebhookEvent::PROCESSING, 'processing_started_at' => now(), 'attempts' => $event->attempts + 1])->save();

            return $event;
        });
        if ($event === null) {
            return;
        }

        try {
            $processor->process($event);
            $event->forceFill(['status' => WebhookEvent::PROCESSED, 'processed_at' => now(), 'last_error' => null, 'quarantine_reason' => null])->save();
        } catch (QuarantineEvent $quarantine) {
            // Not an error to retry: it needs a person (register or activate the number), then connect:release-quarantined.
            $event->forceFill(['status' => WebhookEvent::QUARANTINED, 'quarantine_reason' => mb_substr($quarantine->getMessage(), 0, 255)])->save();
            Log::warning('Webhook event quarantined.', ['webhook_event_id' => $event->id, 'reason' => $event->quarantine_reason]);
        } catch (Throwable $exception) {
            $event->forceFill(['status' => WebhookEvent::FAILED, 'last_error' => mb_substr(get_class($exception).': '.$exception->getMessage(), 0, 500)])->save();
            Log::error('Webhook event processing failed.', ['webhook_event_id' => $event->id, 'attempts' => $event->attempts, 'exception' => get_class($exception)]);
        }
    }
}
