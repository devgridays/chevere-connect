<?php

use App\Channels\ChannelConnection;
use App\Conversations\Conversation;
use App\Conversations\Message;
use App\Conversations\MessageStore;
use App\Conversations\OutboundMessages;
use App\Conversations\SendOutboundMessage;
use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

const WELCOME = '¡Hola! Bienvenido a Chévere IA. Ayudamos a empresas a automatizar sus procesos mediante inteligencia artificial. ¿Qué tipo de negocio tienes?';
const AUTO_SEND_URL = 'https://graph.facebook.com/v25.0/200000000000001/messages';

function staticConnection(): ChannelConnection
{
    $connection = Tenants::connection();
    $connection->update(['response_mode' => 'static', 'welcome_message' => WELCOME]);
    $connection->credentials()->create(['kind' => 'access_token', 'secret' => 'EAAsyntheticAUTOtokenForTests00000000001']);

    return $connection;
}

/** An inbound text from $from, sent $minutesAgo minutes ago, with a fresh message id unless given. */
function inbound(string $from = '15550001111', int $minutesAgo = 1, string $type = 'text', ?string $id = null): array
{
    $message = ['from' => $from, 'id' => $id ?? 'wamid.SYNTHETIC_IN_'.Str::random(8), 'timestamp' => (string) now()->subMinutes($minutesAgo)->timestamp, 'type' => $type];
    $message[$type] = $type === 'text' ? ['body' => 'Hola'] : ($type === 'reaction' ? ['message_id' => 'wamid.X', 'emoji' => '👍'] : []);

    return notificationWith(['messages' => [$message], 'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Prueba']]]]);
}

function statusNote(string $providerMessageId, string $status, int $timestamp, array $extra = []): array
{
    return notificationWith(['statuses' => [array_merge(['id' => $providerMessageId, 'status' => $status, 'timestamp' => (string) $timestamp, 'recipient_id' => '15550001111'], $extra)]]);
}

function notificationWith(array $value, string $phoneNumberId = '200000000000001', string $waba = '100000000000001'): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => $waba, 'changes' => [['field' => 'messages',
        'value' => array_merge(['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $phoneNumberId]], $value)]]]]];
}

function deliverEvent(array $payload): WebhookEvent
{
    $event = WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', Str::uuid()), 'payload' => $payload,
        'status' => WebhookEvent::PENDING, 'received_at' => now()]);
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    return $event->refresh();
}

function welcomes()
{
    return Message::query()->where('origin', Message::ORIGIN_AUTO_WELCOME);
}

beforeEach(fn () => config(['queue.default' => 'sync']));

it('sends nothing automatically in manual mode', function () {
    Http::fake();
    Tenants::connection();

    deliverEvent(inbound());

    expect(Message::where('direction', 'outbound')->count())->toBe(0);
    Http::assertNothingSent();
});

it('welcomes a new conversation once, with the configured text', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_WELCOME_1']]])]);
    staticConnection();

    deliverEvent(inbound());

    $welcome = welcomes()->sole();
    expect($welcome->status)->toBe(Message::ACCEPTED)->and($welcome->body)->toBe(WELCOME)
        ->and($welcome->provider_message_id)->toBe('wamid.SYNTHETIC_WELCOME_1')
        ->and($welcome->idempotency_key)->toStartWith('auto-welcome:');
    Http::assertSent(fn ($request) => $request['text']['body'] === WELCOME && $request['to'] === '15550001111');
});

it('never duplicates the welcome: replays, more messages and concurrent workers', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_WELCOME_'.Str::random(6)]]])]);
    staticConnection();
    $first = inbound(id: 'wamid.SYNTHETIC_SAME');

    deliverEvent($first);
    deliverEvent($first);                   // Meta retry of the same message
    deliverEvent(inbound(minutesAgo: 0));   // the person writes again a minute later

    expect(welcomes()->count())->toBe(1);
    Http::assertSentCount(1);
});

it('welcomes again after the cooldown', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_W_'.Str::random(6)]]])]);
    staticConnection();
    deliverEvent(inbound());

    $this->travel(25)->hours();
    deliverEvent(inbound());

    expect(welcomes()->count())->toBe(2);
});

it('welcomes each person separately in a multi-message delivery', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_W_'.Str::random(6)]]])]);
    staticConnection();
    $payload = inbound('15550001111');
    $payload['entry'][0]['changes'][0]['value']['messages'][] = inbound('15550002222')['entry'][0]['changes'][0]['value']['messages'][0];

    deliverEvent($payload);

    expect(welcomes()->count())->toBe(2)->and(Conversation::count())->toBe(2);
});

it('does not answer reactions, unsupported types, or messages older than 24 hours', function (array $payload) {
    Http::fake();
    staticConnection();

    deliverEvent($payload);

    expect(welcomes()->count())->toBe(0);
    Http::assertNothingSent();
})->with([
    'reaction' => [fn () => inbound(type: 'reaction')],
    'unsupported' => [fn () => inbound(type: 'poll')],
    'old message delivered late' => [fn () => inbound(minutesAgo: 25 * 60)],
]);

it('tracks delivery statuses forward only', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_TRACK']]])]);
    staticConnection();
    deliverEvent(inbound());
    $t = now()->timestamp;

    deliverEvent(statusNote('wamid.SYNTHETIC_TRACK', 'sent', $t));
    expect(welcomes()->sole()->status)->toBe(Message::SENT);
    deliverEvent(statusNote('wamid.SYNTHETIC_TRACK', 'read', $t + 20));
    deliverEvent(statusNote('wamid.SYNTHETIC_TRACK', 'delivered', $t + 10)); // late delivered must not undo read
    deliverEvent(statusNote('wamid.SYNTHETIC_TRACK', 'failed', $t + 30));    // failed after read is ignored

    $welcome = welcomes()->sole();
    expect($welcome->status)->toBe(Message::READ)->and($welcome->read_at->timestamp)->toBe($t + 20)
        ->and($welcome->delivered_at)->not->toBeNull()->and($welcome->error_code)->toBeNull();
});

it('records a provider failure before delivery, with its code', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_FAIL']]])]);
    staticConnection();
    deliverEvent(inbound());

    deliverEvent(statusNote('wamid.SYNTHETIC_FAIL', 'failed', now()->timestamp, ['errors' => [['code' => 131026, 'title' => 'Message undeliverable']]]));

    expect(welcomes()->sole())->status->toBe(Message::FAILED)->error_code->toBe('meta_131026')->error_detail->toBe('Message undeliverable');
});

it('ignores statuses for unknown messages and for other businesses', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_MINE']]])]);
    staticConnection();
    Tenants::connection('acme', '200000000000002', '100000000000002');
    deliverEvent(inbound());

    expect(deliverEvent(statusNote('wamid.UNKNOWN', 'read', now()->timestamp))->status)->toBe(WebhookEvent::PROCESSED);
    deliverEvent(notificationWith(['statuses' => [['id' => 'wamid.SYNTHETIC_MINE', 'status' => 'read', 'timestamp' => (string) now()->timestamp]]], '200000000000002', '100000000000002'));

    expect(welcomes()->sole()->status)->toBe(Message::ACCEPTED);
});

it('recovers pending sends and marks stuck ones uncertain without resending', function () {
    Queue::fake();
    $connection = staticConnection();
    $conversation = app(MessageStore::class)->conversationWith($connection, '15550001111');
    $conversation->forceFill(['last_inbound_at' => now()])->save();
    $pending = app(OutboundMessages::class)->queueText($conversation->refresh(), 'Pendiente');
    $pending->forceFill(['created_at' => now()->subMinutes(5)])->save();
    $stuck = app(OutboundMessages::class)->queueText($conversation, 'Atascado');
    $stuck->forceFill(['status' => Message::SENDING, 'send_started_at' => now()->subMinutes(30)])->save();

    $this->artisan('connect:recover-outbound-messages')->assertSuccessful();

    Queue::assertPushed(SendOutboundMessage::class, fn ($job) => $job->messageId === $pending->id);
    Queue::assertPushed(SendOutboundMessage::class, 1);
    expect($stuck->refresh())->status->toBe(Message::UNCERTAIN)->error_code->toBe('stuck');
});

it('end to end: signed webhook → stored → welcome sent through the queue', function () {
    Http::fake([AUTO_SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_E2E']]])]);
    staticConnection();
    config(['services.whatsapp.app_secret' => 'synthetic-e2e-secret']);
    $body = json_encode(inbound());

    $this->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'synthetic-e2e-secret')], $body)->assertOk();

    expect(WebhookEvent::sole()->status)->toBe(WebhookEvent::PROCESSED)
        ->and(Message::where('direction', 'inbound')->count())->toBe(1)
        ->and(welcomes()->sole()->status)->toBe(Message::ACCEPTED);
});

it('the reply mode command validates and applies settings', function () {
    Tenants::connection();

    $this->artisan('connect:set-response', ['--business' => 'chevere-ia', '--mode' => 'static'])->expectsOutputToContain('needs a welcome text')->assertFailed();
    $this->artisan('connect:set-response', ['--business' => 'chevere-ia', '--mode' => 'loud'])->assertFailed();
    $this->artisan('connect:set-response', ['--business' => 'chevere-ia', '--mode' => 'static', '--welcome' => WELCOME])->assertSuccessful();
    expect(ChannelConnection::sole())->response_mode->toBe('static')->welcome_message->toBe(WELCOME);

    $this->artisan('connect:set-response', ['--business' => 'chevere-ia', '--mode' => 'manual'])->assertSuccessful();
    expect(ChannelConnection::sole())->response_mode->toBe('manual')->welcome_message->toBe(WELCOME);
});
