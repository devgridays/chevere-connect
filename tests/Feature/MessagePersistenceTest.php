<?php

use App\Channels\WhatsApp\WhatsAppNotificationParser;
use App\Conversations\Contact;
use App\Conversations\ContactIdentity;
use App\Conversations\Conversation;
use App\Conversations\Message;
use App\Conversations\MessageStore;
use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookEventProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

function loadFixture(string $name): array
{
    return json_decode(file_get_contents(base_path("tests/Fixtures/whatsapp/{$name}.json")), true);
}

function runEvent(array $payload, ?string $hashSeed = null): WebhookEvent
{
    $event = WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', $hashSeed ?? Str::uuid()),
        'payload' => $payload, 'status' => WebhookEvent::PENDING, 'received_at' => now()]);
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    return $event->refresh();
}

/** The same notification, re-wrapped the way Meta does on a retry (different envelope bytes). */
function withEnvelopeNoise(array $payload): array
{
    $payload['entry'][0]['changes'][0]['value']['retry_note'] = Str::uuid()->toString();

    return $payload;
}

it('saves a text message with contact, identity and conversation, body encrypted', function () {
    $connection = Tenants::connection();

    $event = runEvent(loadFixture('text_message'));

    expect($event->status)->toBe(WebhookEvent::PROCESSED);
    $message = Message::sole();
    expect($message->body)->toBe('Hola, quiero conocer las soluciones de Chévere IA.')
        ->and($message->type)->toBe('text')->and($message->direction)->toBe('inbound')
        ->and($message->provider_message_id)->toBe('wamid.SYNTHETIC0000000000000000000001')
        ->and($message->business_id)->toBe($connection->business_id)
        ->and($message->webhook_event_id)->toBe($event->id)
        ->and($message->sent_at->timestamp)->toBe(1795814400);

    expect(ContactIdentity::sole())->external_id->toBe('15550001111')->profile_name->toBe('Cliente Prueba');
    $conversation = Conversation::sole();
    expect($conversation->channel_connection_id)->toBe($connection->id)
        ->and($conversation->last_inbound_at->timestamp)->toBe(1795814400)
        ->and(Contact::sole()->last_inbound_at->timestamp)->toBe(1795814400);

    expect(DB::table('messages')->value('body'))->not->toContain('Chévere');
});

it('stores a message once when the same event is replayed', function () {
    Tenants::connection();
    $event = runEvent(loadFixture('text_message'));

    $event->forceFill(['status' => WebhookEvent::PENDING])->save();
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));

    expect($event->refresh()->status)->toBe(WebhookEvent::PROCESSED)
        ->and(Message::count())->toBe(1)->and(Conversation::count())->toBe(1)->and(Contact::count())->toBe(1);
});

it('stores a message once when Meta retries it in a different delivery', function () {
    Tenants::connection();
    runEvent(loadFixture('text_message'));
    runEvent(withEnvelopeNoise(loadFixture('text_message')));

    expect(WebhookEvent::count())->toBe(2)->and(Message::count())->toBe(1);
});

it('saves every message of a multi-message delivery, per contact', function () {
    Tenants::connection();

    runEvent(loadFixture('multi_message'));

    expect(Message::count())->toBe(3)->and(Contact::count())->toBe(2)->and(Conversation::count())->toBe(2);
    $ana = ContactIdentity::where('external_id', '15550001111')->sole();
    expect(Conversation::where('contact_id', $ana->contact_id)->sole()->last_inbound_at->timestamp)->toBe(1795814520);
});

it('keeps only documented fields and marks unknown types as unsupported', function () {
    Tenants::connection();
    runEvent(loadFixture('multi_message'));

    $image = Message::where('provider_message_id', 'wamid.SYNTHETIC_MULTI_2')->sole();
    expect($image->type)->toBe('image')->and($image->body)->toBeNull()
        ->and($image->content)->toBe(['id' => '900000000000001', 'mime_type' => 'image/jpeg', 'sha256' => 'c3ludGhldGlj', 'caption' => 'Mi local']);

    $poll = Message::where('provider_message_id', 'wamid.SYNTHETIC_MULTI_3')->sole();
    expect($poll->type)->toBe('unsupported')
        ->and($poll->content)->toBe(['original_type' => 'poll', 'reply_to' => 'wamid.SYNTHETIC_MULTI_1']);
});

it('processes status-only notifications without creating messages', function () {
    Tenants::connection();

    $event = runEvent(loadFixture('status_only'));

    expect($event->status)->toBe(WebhookEvent::PROCESSED)->and(Message::count())->toBe(0)->and(Contact::count())->toBe(0);
    expect(app(WhatsAppNotificationParser::class)->parse(loadFixture('status_only'))->statusUpdates)->toBe(2);
});

it('never moves last inbound time backwards when an older message arrives late', function () {
    Tenants::connection();
    $newer = loadFixture('text_message');
    $older = loadFixture('text_message');
    $older['entry'][0]['changes'][0]['value']['messages'][0]['id'] = 'wamid.SYNTHETIC_OLDER';
    $older['entry'][0]['changes'][0]['value']['messages'][0]['timestamp'] = '1795810000';

    runEvent($newer);
    runEvent($older);

    expect(Message::count())->toBe(2)->and(Conversation::sole()->last_inbound_at->timestamp)->toBe(1795814400);
});

it('skips messages missing sender, id or time without failing the event', function () {
    Tenants::connection();
    $payload = loadFixture('text_message');
    unset($payload['entry'][0]['changes'][0]['value']['messages'][0]['from']);

    expect(runEvent($payload)->status)->toBe(WebhookEvent::PROCESSED)->and(Message::count())->toBe(0);
});

it('keeps businesses apart: the same person writing to two businesses becomes two contacts', function () {
    $chevere = Tenants::connection('chevere-ia', '200000000000001', '100000000000001');
    $acme = Tenants::connection('acme', '200000000000002', '100000000000002');
    $toAcme = loadFixture('text_message');
    $toAcme['entry'][0]['id'] = '100000000000002';
    $toAcme['entry'][0]['changes'][0]['value']['metadata']['phone_number_id'] = '200000000000002';
    $toAcme['entry'][0]['changes'][0]['value']['messages'][0]['id'] = 'wamid.SYNTHETIC_ACME_1';

    runEvent(loadFixture('text_message'));
    runEvent($toAcme);

    expect(Contact::count())->toBe(2)
        ->and(Message::where('business_id', $chevere->business_id)->pluck('provider_message_id')->all())->toBe(['wamid.SYNTHETIC0000000000000000000001'])
        ->and(Message::where('business_id', $acme->business_id)->pluck('provider_message_id')->all())->toBe(['wamid.SYNTHETIC_ACME_1']);
});

it('the database refuses cross-business links and duplicate message ids', function () {
    $chevere = Tenants::connection('chevere-ia', '200000000000001', '100000000000001');
    $acme = Tenants::connection('acme', '200000000000002', '100000000000002');
    runEvent(loadFixture('text_message'));
    $chevereContact = Contact::sole();
    $conversation = Conversation::sole();

    // A conversation on Acme's number pointing to Chévere IA's contact.
    expect(fn () => DB::transaction(fn () => DB::table('conversations')->insert(['id' => (string) Str::ulid(), 'business_id' => $acme->business_id,
        'channel_connection_id' => $acme->id, 'contact_id' => $chevereContact->id, 'status' => 'open'])))->toThrow(QueryException::class);

    // A message for Acme inside Chévere IA's conversation.
    expect(fn () => DB::transaction(fn () => DB::table('messages')->insert(['id' => (string) Str::ulid(), 'business_id' => $acme->business_id, 'conversation_id' => $conversation->id,
        'provider' => 'whatsapp', 'provider_message_id' => 'wamid.X', 'direction' => 'inbound', 'type' => 'text', 'sent_at' => now()])))->toThrow(QueryException::class);

    // The same provider message id twice for the same business.
    expect(fn () => DB::transaction(fn () => DB::table('messages')->insert(['id' => (string) Str::ulid(), 'business_id' => $chevere->business_id, 'conversation_id' => $conversation->id,
        'provider' => 'whatsapp', 'provider_message_id' => 'wamid.SYNTHETIC0000000000000000000001', 'direction' => 'inbound', 'type' => 'text', 'sent_at' => now()])))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses to store a message under a connection it was not sent to', function () {
    Tenants::connection('chevere-ia', '200000000000001', '100000000000001');
    $other = Tenants::connection('acme', '200000000000002', '100000000000002');
    $message = app(WhatsAppNotificationParser::class)->parse(loadFixture('text_message'))->messages[0];

    expect(fn () => app(MessageStore::class)->storeInbound($other, $message))->toThrow(RuntimeException::class);
});

it('reuses the contact created by a concurrent worker', function () {
    $connection = Tenants::connection();
    $message = app(WhatsAppNotificationParser::class)->parse(loadFixture('text_message'))->messages[0];

    // Another worker created this person between our lookup and our insert.
    $contactId = (string) Str::ulid();
    DB::table('contacts')->insert(['id' => $contactId, 'business_id' => $connection->business_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('contact_identities')->insert(['id' => (string) Str::ulid(), 'business_id' => $connection->business_id, 'contact_id' => $contactId,
        'provider' => 'whatsapp', 'external_id' => '15550001111', 'created_at' => now(), 'updated_at' => now()]);

    expect(app(MessageStore::class)->storeInbound($connection, $message))->toBeTrue()
        ->and(Contact::count())->toBe(1)->and(Conversation::sole()->contact_id)->toBe($contactId);
});
