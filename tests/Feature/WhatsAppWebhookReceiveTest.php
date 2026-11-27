<?php

use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

const RECEIVE_URL = '/api/webhooks/whatsapp';
const TEST_APP_SECRET = 'synthetic-app-secret-for-tests';

beforeEach(function () {
    config(['services.whatsapp.app_secret' => TEST_APP_SECRET]);
});

function whatsappFixture(): string
{
    return file_get_contents(base_path('tests/Fixtures/whatsapp/text_message.json'));
}

function signWebhook(string $body, string $secret = TEST_APP_SECRET): string
{
    return 'sha256='.hash_hmac('sha256', $body, $secret);
}

/** Send exactly these bytes, like Meta does. */
function postRaw($test, string $body, ?string $signature)
{
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($signature !== null) {
        $headers['HTTP_X_HUB_SIGNATURE_256'] = $signature;
    }

    return $test->call('POST', RECEIVE_URL, [], [], [], $headers, $body);
}

it('stores a correctly signed event, encrypted, and answers 200', function () {
    Queue::fake();
    $body = whatsappFixture();

    postRaw($this, $body, signWebhook($body))->assertOk()->assertJson(['status' => 'received']);

    $event = WebhookEvent::sole();
    expect($event->provider)->toBe('whatsapp')
        ->and($event->status)->toBe(WebhookEvent::PENDING)
        ->and($event->payload_sha256)->toBe(hash('sha256', $body))
        ->and($event->payload['entry'][0]['changes'][0]['value']['messages'][0]['id'])->toBe('wamid.SYNTHETIC0000000000000000000001')
        ->and($event->dispatched_at)->not->toBeNull();

    // At rest the phone number and message text are not readable.
    $stored = DB::table('webhook_events')->value('payload');
    expect($stored)->not->toContain('15550001111')->not->toContain('Chévere');

    Queue::assertPushed(ProcessWebhookEvent::class, fn ($job) => $job->eventId === $event->id);
});

it('rejects unsigned, badly signed and wrongly keyed requests without storing anything', function (?string $signature, int $status) {
    Queue::fake();
    postRaw($this, whatsappFixture(), $signature)->assertStatus($status);

    expect(WebhookEvent::count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'no header' => [null, 401],
    'not sha256' => ['sha1=abc', 401],
    'wrong secret' => [fn () => signWebhook(whatsappFixture(), 'another-secret'), 403],
    'garbage' => ['sha256=0000', 403],
]);

it('checks the signature over the exact raw bytes', function () {
    $body = whatsappFixture();
    $reformatted = json_encode(json_decode($body, true));

    postRaw($this, $reformatted, signWebhook($body))->assertForbidden();
    expect(WebhookEvent::count())->toBe(0);
});

it('stores a repeated delivery of the same body only once', function () {
    Queue::fake();
    $body = whatsappFixture();

    postRaw($this, $body, signWebhook($body))->assertOk();
    postRaw($this, $body, signWebhook($body))->assertOk();

    expect(WebhookEvent::count())->toBe(1);
    Queue::assertPushed(ProcessWebhookEvent::class, 1);
});

it('rejects signed bodies that are not a JSON object', function (string $body) {
    postRaw($this, $body, signWebhook($body))->assertStatus(400);
    expect(WebhookEvent::count())->toBe(0);
})->with(['not json' => ['not json'], 'json list' => ['[1,2]']]);

it('rejects bodies over the size limit', function () {
    config(['webhooks.max_body_bytes' => 100]);
    $body = whatsappFixture();
    postRaw($this, $body, signWebhook($body))->assertStatus(413);
});

it('answers 503 when the app secret is not configured', function () {
    config(['services.whatsapp.app_secret' => '']);
    $body = whatsappFixture();
    postRaw($this, $body, signWebhook($body))->assertStatus(503);
    expect(WebhookEvent::count())->toBe(0);
});

it('never writes the payload to the logs', function () {
    Queue::fake();
    Log::spy();
    $body = whatsappFixture();
    postRaw($this, $body, signWebhook($body))->assertOk();

    Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => array_keys($context) === ['webhook_event_id']);
    Log::shouldNotHaveReceived('debug');
});

it('keeps the event and answers 200 even if queueing fails', function () {
    Queue::shouldReceive('push')->andThrow(new RuntimeException('queue down'));
    $body = whatsappFixture();

    postRaw($this, $body, signWebhook($body))->assertOk();
    expect(WebhookEvent::sole()->dispatched_at)->toBeNull();
});
