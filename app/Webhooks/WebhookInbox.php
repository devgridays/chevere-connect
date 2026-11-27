<?php

namespace App\Webhooks;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Stores verified webhook bodies durably and hands them to a worker.
 */
class WebhookInbox
{
    /**
     * Save the event (or find the existing row for an identical body) and
     * dispatch processing once the row is committed.
     *
     * @param  array<string, mixed>  $payload
     */
    public function receive(string $provider, string $rawBody, array $payload): WebhookEvent
    {
        $hash = hash('sha256', $rawBody);

        try {
            $event = DB::transaction(fn () => WebhookEvent::create([
                'provider' => $provider,
                'payload_sha256' => $hash,
                'payload' => $payload,
                'status' => WebhookEvent::PENDING,
                'received_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Same body delivered again (provider retry): already stored, nothing new to process.
            return WebhookEvent::query()->where(['provider' => $provider, 'payload_sha256' => $hash])->firstOrFail();
        }

        try {
            $this->dispatch($event);
        } catch (Throwable $exception) {
            // The event is stored; connect:recover-webhook-events dispatches it within a minute.
            report($exception);
        }

        return $event;
    }

    public function dispatch(WebhookEvent $event): void
    {
        ProcessWebhookEvent::dispatch($event->id);
        $event->forceFill(['dispatched_at' => now()])->save();
    }
}
