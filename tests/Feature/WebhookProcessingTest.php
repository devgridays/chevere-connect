<?php

use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

function storedEvent(array $overrides = []): WebhookEvent
{
    return WebhookEvent::create(array_merge([
        'provider' => 'whatsapp',
        'payload_sha256' => hash('sha256', uniqid('', true)),
        'payload' => ['object' => 'whatsapp_business_account', 'entry' => []],
        'status' => WebhookEvent::PENDING,
        'received_at' => now(),
    ], $overrides));
}

it('processes a pending event once', function () {
    Tenants::connection();
    $event = storedEvent(['payload' => json_decode(file_get_contents(base_path('tests/Fixtures/whatsapp/text_message.json')), true)]);

    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::PROCESSED)->and($event->attempts)->toBe(1)->and($event->processed_at)->not->toBeNull();
});

it('marks an unexpected payload as failed with the reason', function () {
    $event = storedEvent(['payload' => ['object' => 'page']]);

    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    $event->refresh();
    expect($event->status)->toBe(WebhookEvent::FAILED)
        ->and($event->last_error)->toContain('Not a WhatsApp Business Account notification');
});

it('recovers undispatched, stuck and failed events, within the attempt limit', function () {
    Queue::fake();
    $undispatched = storedEvent(['dispatched_at' => null]);
    $recentlyDispatched = storedEvent(['dispatched_at' => now()]);
    $stuck = storedEvent(['status' => WebhookEvent::PROCESSING, 'processing_started_at' => now()->subMinutes(30), 'attempts' => 1, 'dispatched_at' => now()->subMinutes(30)]);
    $failed = storedEvent(['status' => WebhookEvent::FAILED, 'attempts' => 2]);
    $exhausted = storedEvent(['status' => WebhookEvent::FAILED, 'attempts' => 5]);
    $done = storedEvent(['status' => WebhookEvent::PROCESSED, 'processed_at' => now()]);

    $this->artisan('connect:recover-webhook-events')->assertSuccessful();

    Queue::assertPushed(ProcessWebhookEvent::class, 3);
    foreach ([$undispatched, $stuck, $failed] as $event) {
        Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->eventId === $event->id);
    }
    expect($stuck->refresh()->status)->toBe(WebhookEvent::PENDING);
    foreach ([$recentlyDispatched, $exhausted, $done] as $event) {
        Queue::assertNotPushed(ProcessWebhookEvent::class, fn ($job) => $job->eventId === $event->id);
    }
});

it('prunes old processed and failed payloads on schedule', function () {
    $oldProcessed = storedEvent(['status' => WebhookEvent::PROCESSED, 'processed_at' => now()->subDays(31)]);
    $recentProcessed = storedEvent(['status' => WebhookEvent::PROCESSED, 'processed_at' => now()->subDays(5)]);
    $oldFailed = storedEvent(['status' => WebhookEvent::FAILED]);
    $oldFailed->forceFill(['updated_at' => now()->subDays(91)])->saveQuietly();
    $recentFailed = storedEvent(['status' => WebhookEvent::FAILED]);
    $pending = storedEvent(['received_at' => now()->subDays(200)]);

    $this->artisan('model:prune', ['--model' => [WebhookEvent::class]])->assertSuccessful();

    expect(WebhookEvent::pluck('id')->sort()->values()->all())
        ->toBe(collect([$recentProcessed->id, $recentFailed->id, $pending->id])->sort()->values()->all());
    expect(WebhookEvent::find($oldProcessed->id))->toBeNull()->and(WebhookEvent::find($oldFailed->id))->toBeNull();
});

it('end to end: a signed delivery is stored and processed by the queue', function () {
    Tenants::connection();
    config(['services.whatsapp.app_secret' => 'synthetic-e2e-secret', 'queue.default' => 'sync']);
    $body = file_get_contents(base_path('tests/Fixtures/whatsapp/text_message.json'));

    $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'synthetic-e2e-secret')], $body)
        ->assertOk();

    expect(WebhookEvent::sole()->status)->toBe(WebhookEvent::PROCESSED);
});
