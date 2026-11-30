<?php

use App\Api\ApiClient;
use App\Channels\Email\AgentsEvents;
use App\Channels\Email\EmailText;
use App\Channels\Email\InboundAddresses;
use App\Channels\Email\InboundEmail;
use App\Channels\Email\SvixSignature;
use App\Tenancy\Business;
use App\Webhooks\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const INBOUND_URL = '/api/webhooks/resend/inbound';
const INBOUND_SECRET = 'whsec_c3ludGhldGljLXJlc2VuZC1zZWNyZXQtZm9yLXRlc3Rz';
const AGENTS_SECRET = 'synthetic-agents-event-secret-for-tests-0123456789';

beforeEach(function () {
    config(['services.inbound_email.webhook_secret' => INBOUND_SECRET, 'services.inbound_email.api_key' => 're_synthetic',
        'services.inbound_email.api_url' => 'https://resend.test', 'services.inbound_email.domain' => 'in.chevereia.com',
        'services.agents.events_url' => 'https://agents.test/api/v1/events', 'services.agents.event_secret' => AGENTS_SECRET]);
});

function inboundBusiness(string $slug = 'safe-clean-rd'): array
{
    $business = Business::create(['slug' => $slug, 'name' => ucfirst($slug)]);

    return [$business, app(InboundAddresses::class)->ensure($business)];
}

function resendNotification(string $emailId = 'em_0001', array $to = ['someone@gmail.com']): string
{
    return json_encode(['type' => 'email.received', 'created_at' => '2026-11-29T14:00:00.000Z',
        'data' => ['email_id' => $emailId, 'from' => 'Cliente <cliente@example.com>', 'to' => $to, 'subject' => 'Servicio urgente', 'attachments' => []]]);
}

function postInbound($test, string $body, ?string $secret = INBOUND_SECRET, ?int $timestamp = null)
{
    $timestamp ??= time();
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    if ($secret !== null) {
        $headers += ['HTTP_SVIX_ID' => 'msg_test', 'HTTP_SVIX_TIMESTAMP' => (string) $timestamp,
            'HTTP_SVIX_SIGNATURE' => SvixSignature::sign($secret, 'msg_test', $timestamp, $body)];
    }

    return $test->call('POST', INBOUND_URL, [], [], [], $headers, $body);
}

/** What Resend returns for GET /emails/receiving/{id}. */
function resendEmail(array $overrides = []): array
{
    return array_merge(['object' => 'email', 'id' => 'em_0001', 'from' => 'Cliente <cliente@example.com>', 'to' => ['ana@gmail.com'],
        'cc' => [], 'received_for' => [], 'subject' => 'Servicio urgente', 'created_at' => '2026-11-29T14:00:00.000Z',
        'html' => '<p>Necesitamos limpieza <b>hoy</b> antes de las 3 PM.</p>', 'text' => null,
        'headers' => ['Date' => 'Sun, 29 Nov 2026 10:00:00 -0400'], 'message_id' => '<abc@mail.example.com>', 'attachments' => []], $overrides);
}

function fakeResendAndAgents(array $email, int $agentsStatus = 202): void
{
    Http::fake([
        'https://resend.test/emails/receiving/*' => Http::response($email),
        'https://agents.test/*' => Http::response(['accepted' => true], $agentsStatus),
    ]);
}

it('receives a signed email for a known address and hands it to Agents, signed, then forgets the text', function () {
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address]]));

    postInbound($this, resendNotification())->assertOk()->assertJson(['status' => 'received']);

    $email = InboundEmail::firstOrFail();
    expect($email->status)->toBe(InboundEmail::DELIVERED)
        ->and($email->content)->toBeNull()
        ->and($email->content_cleared_at)->not->toBeNull()
        ->and($email->sender_domain)->toBe('example.com');
    Http::assertSent(function (Request $request) {
        if ($request->url() !== 'https://agents.test/api/v1/events') {
            return false;
        }
        [$t, $v1] = [str($request->header('X-Chevere-Signature')[0])->between('t=', ','), str($request->header('X-Chevere-Signature')[0])->after('v1=')];
        $event = json_decode($request->body(), true);

        return hash_equals(hash_hmac('sha256', $t.'.'.$request->body(), AGENTS_SECRET), (string) $v1)
            && $event['workspace_id'] === 'safe-clean-rd' && $event['provider'] === 'resend_inbound'
            && $event['email']['text'] === 'Necesitamos limpieza hoy antes de las 3 PM.'
            && $event['email']['received_at'] === '2026-11-29T10:00:00-04:00' && $event['email']['received_at_source'] === 'header'
            && $event['email']['from'] === 'cliente@example.com' && $event['event_id'] === 'evt_'.InboundEmail::first()->id;
    });
});

it('refuses unsigned, badly signed and old notifications, storing nothing', function () {
    inboundBusiness();
    $body = resendNotification();
    postInbound($this, $body, null)->assertStatus(401);
    postInbound($this, $body, 'whsec_'.base64_encode('a-different-secret'))->assertStatus(401);
    postInbound($this, $body, INBOUND_SECRET, time() - 3600)->assertStatus(401);
    expect(WebhookEvent::count())->toBe(0);
});

it('answers 503 when the webhook secret is not set', function () {
    config(['services.inbound_email.webhook_secret' => null]);
    postInbound($this, resendNotification())->assertStatus(503);
});

it('rejects an email for an unknown address and passes nothing on', function () {
    inboundBusiness();
    fakeResendAndAgents(resendEmail(['to' => ['nobody-abc123@in.chevereia.com']]));
    postInbound($this, resendNotification())->assertOk();
    $email = InboundEmail::firstOrFail();
    expect($email->status)->toBe(InboundEmail::REJECTED)->and($email->business_id)->toBeNull()->and($email->content)->toBeNull();
    Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://agents.test'));
});

it('does not accept a replaced (rotated) address', function () {
    [$business, $old] = inboundBusiness();
    app(InboundAddresses::class)->ensure($business, rotate: true);
    fakeResendAndAgents(resendEmail(['received_for' => [$old->address]]));
    postInbound($this, resendNotification())->assertOk();
    expect(InboundEmail::first()->status)->toBe(InboundEmail::REJECTED);
});

it('ignores the same notification twice and the same email forwarded twice', function () {
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address]]));
    postInbound($this, resendNotification('em_0001'))->assertOk();
    postInbound($this, resendNotification('em_0001'))->assertOk();
    fakeResendAndAgents(resendEmail(['id' => 'em_0002', 'received_for' => [$address->address]]));
    postInbound($this, resendNotification('em_0002'))->assertOk();
    expect(InboundEmail::count())->toBe(1); // em_0002 has the same Message-ID: the same email forwarded twice
    Http::assertSentCount(1); // since the last fake: em_0002 was read from Resend but not delivered
});

it('captures the Gmail confirmation code and does not pass it on', function () {
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['from' => 'Gmail Team <forwarding-noreply@google.com>', 'subject' => '(#123) Gmail Forwarding Confirmation - Receive Mail from ana@gmail.com',
        'received_for' => [$address->address], 'html' => null,
        'text' => "ana@gmail.com has requested to automatically forward mail to your email address.\nConfirmation code: 123456789\nTo allow, click: https://mail-settings.google.com/mail/vf-%5BANGjdJ_x%5D-abc"]));
    postInbound($this, resendNotification())->assertOk();

    expect(InboundEmail::first()->status)->toBe(InboundEmail::GMAIL_CONFIRMATION)
        ->and($address->refresh()->gmail_confirmation)->toBe(['code' => '123456789', 'link' => 'https://mail-settings.google.com/mail/vf-%5BANGjdJ_x%5D-abc']);
    expect(DB::table('inbound_email_addresses')->value('gmail_confirmation'))->not->toContain('123456789'); // encrypted at rest
    Http::assertNotSent(fn (Request $r) => str_starts_with($r->url(), 'https://agents.test'));
});

it('reads the original sender, subject and date from a manually forwarded email', function () {
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address], 'subject' => 'Fwd: Limpieza post-evento', 'html' => null,
        'text' => "Mira esto\n\n---------- Forwarded message ---------\nFrom: Laura Méndez <laura@example.org>\nDate: Fri, 20 Nov 2026 20:41:00 -0400\nSubject: Limpieza urgente post-evento\nTo: Ana <ana@gmail.com>\n\nTenemos que entregar el salón limpio mañana a las 9 AM."]));
    postInbound($this, resendNotification())->assertOk();
    Http::assertSent(function (Request $request) {
        $event = json_decode($request->body(), true);

        return $request->url() === 'https://agents.test/api/v1/events' && $event['email']['from'] === 'laura@example.org'
            && $event['email']['from_name'] === 'Laura Méndez' && $event['email']['subject'] === 'Limpieza urgente post-evento'
            && $event['email']['forwarded'] === true && $event['email']['received_at'] === '2026-11-20T20:41:00-04:00'
            && $event['email']['text'] === 'Tenemos que entregar el salón limpio mañana a las 9 AM.';
    });
});

it('waits, encrypted, when Agents is not set up yet, and keeps trying', function () {
    config(['services.agents.events_url' => null]);
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address]]));
    postInbound($this, resendNotification())->assertOk();
    $email = InboundEmail::first();
    [, $reader] = ApiClient::issue('reader', ['businesses:read']);
    $this->withHeaders(['Authorization' => 'Bearer '.$reader])->getJson('/api/v1/businesses/safe-clean-rd/inbound-email')
        ->assertJsonPath('data.emails_received', 1)->assertJsonPath('data.last_email_at', '2026-11-29T14:00:00+00:00');
    expect($email->status)->toBe(InboundEmail::WAITING)->and($email->content['text'])->toContain('limpieza')
        ->and(DB::table('inbound_emails')->value('content'))->not->toContain('limpieza');
});

it('retries when Agents is down, then marks it failed after the last retry', function () {
    [, $address] = inboundBusiness();
    $agentsStatus = 503;
    Http::fake([
        'https://resend.test/emails/receiving/*' => Http::response(resendEmail(['received_for' => [$address->address]])),
        'https://agents.test/*' => function () use (&$agentsStatus) {
            return Http::response(['ok' => true], $agentsStatus);
        },
    ]);
    postInbound($this, resendNotification())->assertOk();
    $email = InboundEmail::first();
    expect($email->status)->toBe(InboundEmail::PENDING)->and($email->delivery_attempts)->toBe(1)
        ->and($email->next_attempt_at->diffInMinutes(now(), true))->toBeLessThan(1.1);

    foreach (array_slice(AgentsEvents::RETRY_MINUTES, 1) as $minutes) {
        $this->travel($minutes + 1)->minutes();
        $this->artisan('connect:deliver-inbound-emails')->assertSuccessful();
    }
    $this->travel(400)->minutes();
    $this->artisan('connect:deliver-inbound-emails')->assertSuccessful();
    $email->refresh();
    expect($email->status)->toBe(InboundEmail::FAILED)->and($email->delivery_attempts)->toBe(6)->and($email->content)->not->toBeNull();

    $agentsStatus = 202;
    $this->artisan('connect:retry-inbound-emails', ['--failed' => true])->assertSuccessful();
    $this->artisan('connect:deliver-inbound-emails')->assertSuccessful();
    expect($email->refresh()->status)->toBe(InboundEmail::DELIVERED)->and($email->content)->toBeNull();
});

it('marks it failed at once when Agents refuses the event', function () {
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address]]), 422);
    postInbound($this, resendNotification())->assertOk();
    expect(InboundEmail::first()->status)->toBe(InboundEmail::FAILED);
});

it('removes kept text after 7 days', function () {
    config(['services.agents.events_url' => null]);
    [, $address] = inboundBusiness();
    fakeResendAndAgents(resendEmail(['received_for' => [$address->address]]));
    postInbound($this, resendNotification())->assertOk();
    $this->travel(8)->days();
    $this->artisan('connect:prune-inbound-emails')->assertSuccessful();
    $email = InboundEmail::first();
    expect($email->status)->toBe(InboundEmail::EXPIRED)->and($email->content)->toBeNull();
});

it('cleans HTML: no scripts, styles, hidden text or tracking images', function () {
    $html = '<html><head><style>p{}</style><title>x</title></head><body><script>alert(1)</script><p>Hola</p>'
        .'<div style="display: none">oculto</div><span hidden>secreto</span><img src="https://t.example/pixel.gif">'
        .'<p>Línea&nbsp;dos<br>tres</p><a href="https://track.example/x">Ver</a></body></html>';
    expect(EmailText::fromHtml($html))->toBe("Hola\n\nLínea dos\ntres\nVer");
});

it('removes quoted earlier replies and cuts long texts', function () {
    expect(EmailText::withoutQuotedReplies("Sí, mañana a las 9.\n\nEl vie, 20 nov 2026 a las 8:41, Laura escribió:\n> ¿Pueden venir?"))->toBe('Sí, mañana a las 9.');
    expect(EmailText::limit(str_repeat('a', 12005), 12000))->toMatchArray(['truncated' => true, 'original_length' => 12005]);
});

it('creates, shows and replaces a business address through the API', function () {
    $business = Business::create(['slug' => 'safe-clean-rd', 'name' => 'Safe Clean RD']);
    [, $writer] = ApiClient::issue('dashboard', ['channels:write', 'businesses:read']);
    $headers = ['Authorization' => 'Bearer '.$writer];

    $created = $this->withHeaders($headers)->putJson('/api/v1/businesses/safe-clean-rd/inbound-email')->assertCreated()->json('data');
    expect($created['address'])->toMatch('/\Asafe-clean-rd-[a-z0-9]{6}@in\.chevereia\.com\z/');
    $this->withHeaders($headers)->putJson('/api/v1/businesses/safe-clean-rd/inbound-email')->assertOk()->assertJsonPath('data.address', $created['address']);
    $rotated = $this->withHeaders($headers)->putJson('/api/v1/businesses/safe-clean-rd/inbound-email', ['rotate' => true])->assertOk()->json('data.address');
    expect($rotated)->not->toBe($created['address']);
    $this->withHeaders($headers)->getJson('/api/v1/businesses/safe-clean-rd/inbound-email')->assertOk()
        ->assertJsonPath('data.address', $rotated)->assertJsonPath('data.gmail_confirmation', null)->assertJsonPath('data.emails_received', 0);
    expect(DB::table('audit_logs')->where('business_id', $business->id)->pluck('action')->all())
        ->toBe(['inbound_email.address_created', 'inbound_email.address_rotated']);
});

it('keeps each business to its own address through the API', function () {
    Business::create(['slug' => 'other', 'name' => 'Other']);
    $mine = Business::create(['slug' => 'mine', 'name' => 'Mine']);
    [, $token] = ApiClient::issue('restricted', ['channels:write', 'businesses:read'], $mine);
    $this->withHeaders(['Authorization' => 'Bearer '.$token])->putJson('/api/v1/businesses/other/inbound-email')->assertNotFound();
    [, $reader] = ApiClient::issue('reader', ['businesses:read']);
    $this->withHeaders(['Authorization' => 'Bearer '.$reader])->putJson('/api/v1/businesses/mine/inbound-email')->assertForbidden();
});
