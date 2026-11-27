<?php

use App\Conversations\Conversation;
use App\Conversations\Message;
use App\Conversations\MessageStore;
use App\Conversations\OutboundMessages;
use App\Conversations\OutsideServiceWindow;
use App\Conversations\SendOutboundMessage;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

const OUT_TOKEN = 'EAAsyntheticOUTBOUNDtokenForTests000000000001';
const SEND_URL = 'https://graph.facebook.com/v25.0/200000000000001/messages';

/** A conversation whose person last wrote $minutesAgo minutes ago, on a number with a token. */
function openConversation(int $minutesAgo = 10, bool $withToken = true): Conversation
{
    $connection = Tenants::connection();
    if ($withToken) {
        $connection->credentials()->create(['kind' => 'access_token', 'secret' => OUT_TOKEN]);
    }
    $conversation = app(MessageStore::class)->conversationWith($connection, '15550001111', 'Cliente Prueba');
    $conversation->forceFill(['last_inbound_at' => now()->subMinutes($minutesAgo)])->save();

    return $conversation->refresh();
}

function outbound(): OutboundMessages
{
    return app(OutboundMessages::class);
}

it('stores the intent first, then sends once with the number\'s own token', function () {
    Http::fake([SEND_URL => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.SYNTHETIC_OUT_1']]])]);
    $conversation = openConversation();

    $message = outbound()->queueText($conversation, '¡Hola! Bienvenido.');
    expect($message->status)->toBe(Message::PENDING)->and($message->provider_message_id)->toBeNull();
    Http::assertNothingSent();

    $message = outbound()->deliver($message);

    expect($message->status)->toBe(Message::ACCEPTED)->and($message->provider_message_id)->toBe('wamid.SYNTHETIC_OUT_1')
        ->and($message->accepted_at)->not->toBeNull()->and($conversation->refresh()->last_message_at)->not->toBeNull();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === SEND_URL
        && $request->hasHeader('Authorization', 'Bearer '.OUT_TOKEN)
        && $request['messaging_product'] === 'whatsapp' && $request['to'] === '15550001111'
        && $request['type'] === 'text' && $request['text'] === ['preview_url' => false, 'body' => '¡Hola! Bienvenido.']);
    expect(DB::table('messages')->value('body'))->not->toContain('Bienvenido');
});

it('never sends the same message twice', function () {
    Http::fake([SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_OUT_2']]])]);
    $message = outbound()->queueText(openConversation(), 'Hola');

    outbound()->deliver($message);
    outbound()->deliver($message);
    (new SendOutboundMessage($message->id))->handle(outbound());

    Http::assertSentCount(1);
});

it('returns the same message for the same idempotency key', function () {
    $conversation = openConversation();
    $first = outbound()->queueText($conversation, 'Hola', 'welcome:'.$conversation->id);
    $second = outbound()->queueText($conversation, 'Hola', 'welcome:'.$conversation->id);

    expect($second->id)->toBe($first->id)->and(Message::count())->toBe(1);
});

it('refuses free text outside the 24-hour window, before and at send time', function () {
    Http::fake();
    expect(fn () => outbound()->queueText(openConversation(minutesAgo: 25 * 60), 'Hola'))->toThrow(OutsideServiceWindow::class);
    expect(Message::count())->toBe(0);

    // Queued inside the window, but the window closed before the worker sent it.
    $conversation = Conversation::sole();
    $conversation->forceFill(['last_inbound_at' => now()->subMinutes(5)])->save();
    $message = outbound()->queueText($conversation->refresh(), 'Hola');
    $conversation->forceFill(['last_inbound_at' => now()->subHours(25)])->save();

    expect(outbound()->deliver($message))->status->toBe(Message::FAILED)->error_code->toBe('window_closed');
    Http::assertNothingSent();
});

it('maps provider answers without retrying', function (Closure $response, string $status, string $code) {
    Http::fake([SEND_URL => $response]);
    $message = outbound()->deliver(outbound()->queueText(openConversation(), 'Hola'));

    expect($message->status)->toBe($status)->and($message->error_code)->toBe($code);
    Http::assertSentCount(1);
})->with([
    'outside window (Meta 131047)' => [fn () => Http::response(['error' => ['message' => 'Re-engagement message', 'code' => 131047]], 400), Message::FAILED, 'meta_131047'],
    'expired token (Meta 190)' => [fn () => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 401), Message::FAILED, 'meta_190'],
    'rate limited' => [fn () => Http::response(['error' => ['message' => 'Rate limit', 'code' => 130429]], 429), Message::FAILED, 'meta_130429'],
    'server error' => [fn () => Http::response(['error' => ['message' => 'Service unavailable', 'code' => 2]], 503), Message::UNCERTAIN, 'http_503'],
    'timeout' => [fn () => Http::failedConnection('cURL error 28: timed out'), Message::UNCERTAIN, 'network'],
    '200 without id' => [fn () => Http::response(['messages' => []]), Message::UNCERTAIN, 'no_message_id'],
]);

it('does not send without a valid token, and says why', function () {
    Http::fake();
    $message = outbound()->deliver(outbound()->queueText(openConversation(withToken: false), 'Hola'));
    expect($message->status)->toBe(Message::FAILED)->and($message->error_code)->toBe('no_token');

    $expired = Conversation::sole()->channelConnection;
    $expired->credentials()->create(['kind' => 'access_token', 'secret' => OUT_TOKEN, 'expires_at' => now()->subDay()]);
    expect(outbound()->deliver(outbound()->queueText(Conversation::sole(), 'Hola de nuevo')))->error_code->toBe('no_token');

    Http::assertNothingSent();
});

it('uses the configured Graph URL and version', function () {
    config(['services.whatsapp.graph_url' => 'https://graph.example.test', 'services.whatsapp.graph_version' => 'v99.0']);
    Http::fake(['https://graph.example.test/v99.0/200000000000001/messages' => Http::response(['messages' => [['id' => 'wamid.X']]])]);

    expect(outbound()->deliver(outbound()->queueText(openConversation(), 'Hola')))->status->toBe(Message::ACCEPTED);
});

it('never logs the token or the text', function () {
    Http::fake([SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_OUT_3']]])]);
    Log::spy();

    outbound()->deliver(outbound()->queueText(openConversation(), 'Texto privado'));

    Log::shouldHaveReceived('info')->withArgs(fn ($m, $c) => ! str_contains(json_encode($c), OUT_TOKEN) && ! str_contains(json_encode($c), 'Texto privado'));
});

it('the database refuses an accepted message without a provider id', function () {
    $message = outbound()->queueText(openConversation(), 'Hola');
    expect(fn () => DB::transaction(fn () => DB::table('messages')->where('id', $message->id)->update(['status' => 'accepted'])))
        ->toThrow(QueryException::class);
});

it('the test command asks for confirmation and can be cancelled', function () {
    Http::fake();
    openConversation();

    $this->artisan('connect:send-test-message', ['--business' => 'chevere-ia', '--to' => '15550001111', '--text' => 'Prueba'])
        ->expectsConfirmation('This sends a REAL WhatsApp message to +15550001111. Continue?', 'no')
        ->expectsOutputToContain('Nothing was sent')->assertSuccessful();

    Http::assertNothingSent();
    expect(Message::count())->toBe(0);
});

it('the test command sends after confirmation and reports the message id', function () {
    Http::fake([SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_CMD']]])]);
    openConversation();

    $this->artisan('connect:send-test-message', ['--business' => 'chevere-ia', '--to' => '+1 555 000 1111', '--text' => 'Prueba'])
        ->expectsConfirmation('This sends a REAL WhatsApp message to +15550001111. Continue?', 'yes')
        ->expectsOutputToContain('wamid.SYNTHETIC_CMD')->assertSuccessful();
    Http::assertSentCount(1);
});

it('the test command needs --skip-window-check when Connect has not seen the person', function () {
    Http::fake([SEND_URL => Http::response(['messages' => [['id' => 'wamid.SYNTHETIC_SKIP']]])]);
    Tenants::connection()->credentials()->create(['kind' => 'access_token', 'secret' => OUT_TOKEN]);

    $this->artisan('connect:send-test-message', ['--business' => 'chevere-ia', '--to' => '15550009999', '--text' => 'Prueba'])
        ->expectsOutputToContain('--skip-window-check')->assertFailed();
    Http::assertNothingSent();

    $this->artisan('connect:send-test-message', ['--business' => 'chevere-ia', '--to' => '15550009999', '--text' => 'Prueba', '--skip-window-check' => true])
        ->expectsConfirmation('This sends a REAL WhatsApp message to +15550009999. Continue?', 'yes')->assertSuccessful();
    Http::assertSentCount(1);
});
