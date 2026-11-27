<?php

use App\Tenancy\Business;
use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

/** A WhatsApp notification for the given (WABA, phone number ID) pairs. */
function notification(array $targets): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => array_map(fn ($t) => [
        'id' => $t[0],
        'changes' => [['field' => 'messages', 'value' => ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $t[1]],
            'messages' => [['from' => '15550001111', 'id' => 'wamid.SYNTHETIC'.uniqid(), 'type' => 'text', 'text' => ['body' => 'Hola']]]]]],
    ], $targets)];
}

function processEvent(array $payload): WebhookEvent
{
    $event = WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', json_encode($payload).uniqid()),
        'payload' => $payload, 'status' => WebhookEvent::PENDING, 'received_at' => now()]);
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    return $event->refresh();
}

it('links an event to the business that owns the receiving number', function () {
    $connection = Tenants::connection('chevere-ia');

    $event = processEvent(notification([[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID]]));

    expect($event->status)->toBe(WebhookEvent::PROCESSED)
        ->and($event->connections->pluck('id')->all())->toBe([$connection->id]);
});

it('keeps each business\'s events separate', function () {
    $chevere = Tenants::connection('chevere-ia', '200000000000001', '100000000000001');
    $acme = Tenants::connection('acme', '200000000000002', '100000000000002');

    $forChevere = processEvent(notification([['100000000000001', '200000000000001']]));
    $forAcme = processEvent(notification([['100000000000002', '200000000000002']]));

    expect(WebhookEvent::forBusiness($chevere->business)->pluck('id')->all())->toBe([$forChevere->id])
        ->and(WebhookEvent::forBusiness($acme->business)->pluck('id')->all())->toBe([$forAcme->id]);
});

it('links one delivery to several businesses when Meta bundles them', function () {
    $chevere = Tenants::connection('chevere-ia', '200000000000001', '100000000000001');
    $acme = Tenants::connection('acme', '200000000000002', '100000000000002');

    $event = processEvent(notification([['100000000000001', '200000000000001'], ['100000000000002', '200000000000002']]));

    expect($event->status)->toBe(WebhookEvent::PROCESSED)
        ->and($event->connections->pluck('id')->sort()->values()->all())->toBe(collect([$chevere->id, $acme->id])->sort()->values()->all());
});

it('quarantines events it cannot safely assign, without linking anything', function (Closure $setup, array $targets, string $reason) {
    $setup();

    $event = processEvent(notification($targets));

    expect($event->status)->toBe(WebhookEvent::QUARANTINED)
        ->and($event->quarantine_reason)->toContain($reason)
        ->and($event->connections)->toHaveCount(0);
})->with([
    'unknown number' => [fn () => null, [['100000000000001', '200000000000009']], 'unknown phone number id 200000000000009'],
    'inactive number' => [fn () => Tenants::connection(active: false), [[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID]], 'inactive connection'],
    'inactive business' => [fn () => Tenants::connection()->business->update(['is_active' => false]), [[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID]], 'inactive connection'],
    'WABA mismatch' => [fn () => Tenants::connection(), [['100000000000999', Tenants::FIXTURE_PHONE_NUMBER_ID]], 'WABA mismatch'],
    'one good, one unknown' => [fn () => Tenants::connection(), [[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID], ['100000000000002', '200000000000002']], 'unknown phone number id 200000000000002'],
    'no entries' => [fn () => null, [], 'no entries or changes'],
]);

it('does not retry quarantined events automatically, but releases them on request', function () {
    Queue::fake();
    $event = processEvent(notification([[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID]]));
    expect($event->status)->toBe(WebhookEvent::QUARANTINED);

    $this->artisan('connect:recover-webhook-events')->assertSuccessful();
    Queue::assertNothingPushed();

    Tenants::connection();
    $this->artisan('connect:release-quarantined')->expectsOutputToContain('Released 1')->assertSuccessful();
    Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->eventId === $event->id);
    expect($event->refresh()->status)->toBe(WebhookEvent::PENDING);
});

it('removes the links when an event is pruned', function () {
    Tenants::connection();
    $event = processEvent(notification([[Tenants::FIXTURE_WABA, Tenants::FIXTURE_PHONE_NUMBER_ID]]));
    $event->forceFill(['processed_at' => now()->subDays(31)])->save();

    $this->artisan('model:prune', ['--model' => [WebhookEvent::class]])->assertSuccessful();

    expect(DB::table('webhook_event_connections')->count())->toBe(0)->and(Business::count())->toBe(1);
});
