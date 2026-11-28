<?php

use App\Api\ApiClient;
use App\Channels\ChannelConnection;
use App\Conversations\Message;
use App\Tenancy\BusinessHours;
use App\Webhooks\ProcessWebhookEvent;
use App\Webhooks\WebhookEvent;
use App\Webhooks\WebhookEventProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\Tenants;

uses(RefreshDatabase::class);

const HOURS_WEEKDAYS = ['mon' => [['09:00', '13:00'], ['14:00', '18:00']], 'tue' => [['09:00', '18:00']], 'wed' => [['09:00', '18:00']],
    'thu' => [['09:00', '18:00']], 'fri' => [['09:00', '18:00']], 'sat' => [], 'sun' => []];
const AFTER_HOURS = 'Gracias por escribirnos. Nuestro horario es de lunes a viernes de 9:00 a 18:00.';

function hoursConnection(string $mode = 'static'): ChannelConnection
{
    $connection = Tenants::connection();
    $connection->update(['response_mode' => $mode, 'welcome_message' => $mode === 'static' ? 'Bienvenido' : null]);
    $connection->credentials()->create(['kind' => 'access_token', 'secret' => 'EAAsyntheticHOURStokenForTests0000000001']);
    $connection->business->update(['timezone' => 'America/Santo_Domingo', 'business_hours' => HOURS_WEEKDAYS, 'after_hours_message' => AFTER_HOURS]);

    return $connection;
}

function hoursInbound(string $from = '15550002222'): void
{
    $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '100000000000001', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => '200000000000001'],
        'contacts' => [['wa_id' => $from, 'profile' => ['name' => 'Prueba']]],
        'messages' => [['from' => $from, 'id' => 'wamid.SYNTHETIC_HOURS_'.Str::random(8), 'timestamp' => (string) now()->subMinute()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hola']]],
    ]]]]]];
    $event = WebhookEvent::create(['provider' => 'whatsapp', 'payload_sha256' => hash('sha256', Str::uuid()), 'payload' => $payload, 'status' => WebhookEvent::PENDING, 'received_at' => now()]);
    (new ProcessWebhookEvent($event->id))->handle(app(WebhookEventProcessor::class));
}

beforeEach(function () {
    config(['queue.default' => 'sync']);
    Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.SENT_'.Str::random(6)]]])]);
});

it('knows when a business is open, in its own time zone', function () {
    // Monday 2026-11-30, 14:30 UTC = 10:30 in Santo Domingo (UTC-4).
    expect(BusinessHours::isOpen(HOURS_WEEKDAYS, 'America/Santo_Domingo', Carbon::parse('2026-11-30 14:30:00', 'UTC')))->toBeTrue()
        ->and(BusinessHours::isOpen(HOURS_WEEKDAYS, 'America/Santo_Domingo', Carbon::parse('2026-11-30 17:30:00', 'UTC')))->toBeFalse()   // 13:30 lunch
        ->and(BusinessHours::isOpen(HOURS_WEEKDAYS, 'America/Santo_Domingo', Carbon::parse('2026-11-30 22:00:00', 'UTC')))->toBeFalse()   // 18:00 closed
        ->and(BusinessHours::isOpen(HOURS_WEEKDAYS, 'America/Santo_Domingo', Carbon::parse('2026-12-05 15:00:00', 'UTC')))->toBeFalse()   // Saturday
        ->and(BusinessHours::isOpen(HOURS_WEEKDAYS, 'Europe/Madrid', Carbon::parse('2026-11-30 09:30:00', 'UTC')))->toBeTrue()            // 10:30 Madrid
        ->and(BusinessHours::isOpen(null, 'America/Santo_Domingo', Carbon::parse('2026-12-06 03:00:00', 'UTC')))->toBeTrue();             // no hours: always open
});

it('validates business hours', function (array $hours) {
    expect(fn () => BusinessHours::normalize($hours))->toThrow(ValidationException::class);
})->with([
    'closing before opening' => [['mon' => [['18:00', '09:00']]]],
    'overlapping ranges' => [['mon' => [['09:00', '14:00'], ['13:00', '18:00']]]],
    'three ranges' => [['mon' => [['08:00', '09:00'], ['10:00', '11:00'], ['12:00', '13:00']]]],
    'bad time' => [['mon' => [['9am', '18:00']]]],
    'unknown day' => [['funday' => []]],
]);

it('stores hours and the after hours message through the API', function () {
    [, $token] = ApiClient::issue('Dashboard', array_keys(ApiClient::SCOPES));
    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->putJson('/api/v1/businesses/acme', [
        'name' => 'Acme', 'timezone' => 'America/Bogota', 'business_hours' => ['mon' => [['14:00', '18:00'], ['09:00', '13:00']]], 'after_hours_message' => '  Cerrado  ',
    ])->assertCreated()->assertJsonPath('data.timezone', 'America/Bogota')
        ->assertJsonPath('data.business_hours.mon', [['09:00', '13:00'], ['14:00', '18:00']])
        ->assertJsonPath('data.business_hours.sun', [])->assertJsonPath('data.after_hours_message', 'Cerrado');

    $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->putJson('/api/v1/businesses/acme', ['timezone' => 'Mars/Base'])->assertUnprocessable();
});

it('answers with the after hours message when closed, and the welcome when open', function () {
    hoursConnection();

    $this->travelTo(Carbon::parse('2026-12-05 15:00:00', 'UTC'));   // Saturday: closed
    hoursInbound('15550002222');
    expect(Message::query()->where('origin', Message::ORIGIN_AUTO_AFTER_HOURS)->count())->toBe(1)
        ->and(Message::query()->where('origin', Message::ORIGIN_AUTO_WELCOME)->count())->toBe(0);

    hoursInbound('15550002222');   // same person writes again: no repeat
    expect(Message::query()->where('origin', Message::ORIGIN_AUTO_AFTER_HOURS)->count())->toBe(1);

    $this->travelTo(Carbon::parse('2026-11-30 14:30:00', 'UTC'));   // Monday 10:30: open
    hoursInbound('15550003333');
    expect(Message::query()->where('origin', Message::ORIGIN_AUTO_WELCOME)->count())->toBe(1);
});

it('sends the after hours message in manual mode too, and nothing when there is no message', function () {
    $connection = hoursConnection('manual');
    $this->travelTo(Carbon::parse('2026-12-05 15:00:00', 'UTC'));
    hoursInbound('15550004444');
    expect(Message::query()->where('origin', Message::ORIGIN_AUTO_AFTER_HOURS)->count())->toBe(1);

    $connection->business->update(['after_hours_message' => null]);
    hoursInbound('15550005555');
    expect(Message::query()->whereNotNull('origin')->where('origin', '!=', Message::ORIGIN_MANUAL)->count())->toBe(1);
});
