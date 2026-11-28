<?php

use App\Api\ApiClient;
use App\Channels\ChannelConnection;
use App\Conversations\Message;
use App\Conversations\MessageStore;
use App\Conversations\SendOutboundMessage;
use App\Tenancy\Business;
use App\Webhooks\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

const API_TOKEN_SECRET = 'EAAsyntheticAPItokenForTests0000000000001';

function apiAs(array $scopes = [], ?Business $business = null): string
{
    [, $token] = ApiClient::issue('Test client', $scopes ?: array_keys(ApiClient::SCOPES), $business);

    return $token;
}

function withToken($test, string $token)
{
    return $test->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
}

/** A business with a number and one conversation that is inside the 24-hour window. */
function businessWithConversation(string $slug = 'chevere-ia', string $phone = '200000000000001', string $waba = '100000000000001')
{
    $connection = Tenants::connection($slug, $phone, $waba);
    $conversation = app(MessageStore::class)->conversationWith($connection, '15550001111', 'Ana Prueba');
    $conversation->forceFill(['last_inbound_at' => now()->subMinutes(5), 'last_message_at' => now()->subMinutes(5)])->save();
    DB::table('messages')->insert(['id' => (string) Str::ulid(), 'business_id' => $connection->business_id, 'conversation_id' => $conversation->id,
        'provider' => 'whatsapp', 'provider_message_id' => 'wamid.SYNTHETIC_API_'.$slug, 'direction' => 'inbound', 'type' => 'text', 'status' => 'received',
        'body' => encrypt('Hola desde '.$slug, false), 'sent_at' => now()->subMinutes(5), 'created_at' => now(), 'updated_at' => now()]);

    return $conversation->refresh();
}

it('rejects missing, wrong and revoked tokens, and checks scopes', function () {
    Tenants::connection();
    $this->getJson('/api/v1/businesses/chevere-ia')->assertUnauthorized();
    withToken($this, 'cc_wrong')->getJson('/api/v1/businesses/chevere-ia')->assertUnauthorized();

    $token = apiAs(['businesses:read']);
    withToken($this, $token)->getJson('/api/v1/businesses/chevere-ia')->assertOk();
    withToken($this, $token)->getJson('/api/v1/businesses/chevere-ia/conversations')->assertForbidden()->assertJson(['missing_scope' => 'conversations:read']);

    ApiClient::query()->update(['revoked_at' => now()]);
    withToken($this, $token)->getJson('/api/v1/businesses/chevere-ia')->assertUnauthorized();
});

it('stores only a hash of the token', function () {
    $token = apiAs();
    expect(DB::table('api_clients')->value('token_hash'))->toBe(hash('sha256', $token))
        ->and(json_encode(ApiClient::sole()))->not->toContain($token)->not->toContain(hash('sha256', $token));
});

it('a client limited to one business cannot see or create others (404, not 403)', function () {
    $chevere = businessWithConversation('chevere-ia');
    $acme = businessWithConversation('acme', '200000000000002', '100000000000002');
    $token = apiAs([], Business::firstWhere('slug', 'acme'));

    withToken($this, $token)->getJson('/api/v1/businesses/acme/conversations')->assertOk()->assertJsonCount(1, 'data');
    withToken($this, $token)->getJson('/api/v1/businesses/chevere-ia')->assertNotFound();
    withToken($this, $token)->getJson("/api/v1/businesses/acme/conversations/{$chevere->id}/messages")->assertNotFound();
    withToken($this, $token)->putJson('/api/v1/businesses/new-client', ['name' => 'New'])->assertNotFound();
    withToken($this, $token)->getJson('/api/v1/status')->assertForbidden();
    expect($acme)->not->toBeNull();
});

it('creates and updates a business by workspace ID, with an audit trail', function () {
    $token = apiAs();

    withToken($this, $token)->putJson('/api/v1/businesses/kelin-martinez-rd', [])->assertStatus(422)->assertJson(['error' => 'name_required']);
    withToken($this, $token)->putJson('/api/v1/businesses/kelin-martinez-rd', ['name' => 'Kelin Martinez Real Estate'])
        ->assertCreated()->assertJson(['data' => ['slug' => 'kelin-martinez-rd', 'name' => 'Kelin Martinez Real Estate', 'is_active' => true, 'channels' => []]]);
    withToken($this, $token)->putJson('/api/v1/businesses/kelin-martinez-rd', ['is_active' => false])->assertOk()->assertJson(['data' => ['is_active' => false]]);
    withToken($this, $token)->putJson('/api/v1/businesses/Not_A_Slug', ['name' => 'X'])->assertStatus(422);

    expect(DB::table('audit_logs')->orderBy('created_at')->pluck('action')->all())->toBe(['business.created', 'business.updated'])
        ->and(DB::table('audit_logs')->value('actor_type'))->toBe('api_client');
});

it('registers a number with a write-only token and reply settings', function () {
    $token = apiAs();
    withToken($this, $token)->putJson('/api/v1/businesses/chevere-ia', ['name' => 'Chévere IA']);

    $response = withToken($this, $token)->putJson('/api/v1/businesses/chevere-ia/channels/whatsapp', [
        'phone_number_id' => '200000000000001', 'waba_id' => '100000000000001', 'display_phone' => '15550000000', 'label' => 'Sandbox',
        'access_token' => API_TOKEN_SECRET, 'token_expires_at' => now()->addMonth()->toIso8601String(),
        'response_mode' => 'static', 'welcome_message' => '¡Hola!',
    ])->assertOk();

    $response->assertJsonPath('data.channels.0.token.state', 'ok')->assertJsonPath('data.channels.0.token.hint', '…0001')
        ->assertJsonPath('data.channels.0.response_mode', 'static');
    expect($response->getContent())->not->toContain(API_TOKEN_SECRET)
        ->and(ChannelConnection::sole()->activeAccessToken->secret)->toBe(API_TOKEN_SECRET)
        ->and(DB::table('audit_logs')->pluck('details')->implode(' '))->not->toContain(API_TOKEN_SECRET)
        ->and(DB::table('audit_logs')->pluck('action')->all())->toContain('channel.created', 'channel.token_rotated');
});

it('refuses a number that belongs to another business, and static mode without text', function () {
    $token = apiAs();
    Tenants::connection('acme');
    withToken($this, $token)->putJson('/api/v1/businesses/chevere-ia', ['name' => 'Chévere IA']);

    withToken($this, $token)->putJson('/api/v1/businesses/chevere-ia/channels/whatsapp', ['phone_number_id' => Tenants::FIXTURE_PHONE_NUMBER_ID, 'waba_id' => Tenants::FIXTURE_WABA])
        ->assertStatus(409)->assertJson(['error' => 'number_taken']);
    withToken($this, $token)->putJson('/api/v1/businesses/chevere-ia/channels/whatsapp', ['phone_number_id' => '200000000000009', 'waba_id' => '100000000000009', 'response_mode' => 'static'])
        ->assertStatus(422)->assertJson(['error' => 'welcome_required']);
    expect(ChannelConnection::count())->toBe(1);
});

it('lists conversations and messages for the business only', function () {
    $conversation = businessWithConversation();
    businessWithConversation('acme', '200000000000002', '100000000000002');
    $token = apiAs();

    withToken($this, $token)->getJson('/api/v1/businesses/chevere-ia/conversations')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.contact.whatsapp', '15550001111')->assertJsonPath('data.0.contact.name', 'Ana Prueba')
        ->assertJsonPath('data.0.window_open', true)->assertJsonPath('data.0.last_message.preview', 'Hola desde chevere-ia');

    withToken($this, $token)->getJson("/api/v1/businesses/chevere-ia/conversations/{$conversation->id}/messages")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.text', 'Hola desde chevere-ia')->assertJsonPath('data.0.direction', 'inbound');
    withToken($this, $token)->getJson("/api/v1/businesses/acme/conversations/{$conversation->id}/messages")->assertNotFound();
});

it('sends a manual reply once per Idempotency-Key and respects the 24-hour window', function () {
    Queue::fake();
    $conversation = businessWithConversation();
    $token = apiAs(['messages:send']);
    $url = "/api/v1/businesses/chevere-ia/conversations/{$conversation->id}/messages";

    $first = withToken($this, $token)->withHeader('Idempotency-Key', 'reply-1')->postJson($url, ['text' => 'Gracias por escribir'])->assertStatus(202);
    $again = withToken($this, $token)->withHeader('Idempotency-Key', 'reply-1')->postJson($url, ['text' => 'Gracias por escribir'])->assertStatus(202);

    expect($again->json('data.id'))->toBe($first->json('data.id'))->and($first->json('data.status'))->toBe('pending');
    expect(Message::where('direction', 'outbound')->sole()->origin)->toBe('manual');
    Queue::assertPushed(SendOutboundMessage::class, 1);

    $conversation->forceFill(['last_inbound_at' => now()->subHours(30)])->save();
    withToken($this, $token)->postJson($url, ['text' => 'Hola'])->assertStatus(422)->assertJson(['error' => 'window_closed']);
    withToken($this, $token)->postJson($url, ['text' => ''])->assertStatus(422);
});

it('reports operational status to platform clients', function () {
    Tenants::connection();
    WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', 'q'), 'payload' => [], 'status' => 'quarantined', 'received_at' => now()]);
    WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', 'p'), 'payload' => [], 'status' => 'pending', 'received_at' => now()->subMinutes(3)]);

    withToken($this, apiAs(['ops:read']))->getJson('/api/v1/status')->assertOk()
        ->assertJsonPath('data.webhook_events.quarantined', 1)->assertJsonPath('data.webhook_events.pending', 1)
        ->assertJsonPath('data.queue.failed_jobs', 0);
});

it('the CLI creates a client, shows the token once, lists and revokes it', function () {
    $this->artisan('connect:create-api-client', ['name' => 'Chévere IA dashboard', '--scope' => ['nope']])->assertFailed();
    $this->artisan('connect:create-api-client', ['name' => 'Chévere IA dashboard', '--all-scopes' => true])
        ->expectsOutputToContain('shown only now')->assertSuccessful();

    $client = ApiClient::sole();
    expect($client->scopes)->toBe(array_keys(ApiClient::SCOPES));
    $this->artisan('connect:api-clients', ['--revoke' => $client->id])->expectsOutputToContain('Revoked')->assertSuccessful();
    expect($client->refresh()->revoked_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->pluck('action')->all())->toBe(['api_client.created', 'api_client.revoked']);
});
