<?php

use Illuminate\Support\Facades\Log;

const VERIFY_URL = '/api/webhooks/whatsapp';
const TEST_VERIFY_TOKEN = 'synthetic-verify-token-for-tests';

beforeEach(function () {
    config(['services.whatsapp.verify_token' => TEST_VERIFY_TOKEN]);
});

/** Build the URL the way Meta does: dotted names, URL encoded values. */
function verifyUrl(array $params): string
{
    return VERIFY_URL.'?'.implode('&', array_map(fn ($k, $v) => $k.'='.rawurlencode((string) $v), array_keys($params), $params));
}

it('answers the challenge as plain text when mode and token match', function () {
    $response = $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => TEST_VERIFY_TOKEN, 'hub.challenge' => '1158201444']));

    $response->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($response->getContent())->toBe('1158201444')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/plain');
});

it('rejects a wrong token with 403 without logging token values', function () {
    Log::spy();

    $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => 'wrong-token', 'hub.challenge' => '123']))
        ->assertForbidden()->assertDontSee('123');

    Log::shouldHaveReceived('notice')->withArgs(fn ($message, $context) => $context['reason'] === 'token'
        && ! str_contains(json_encode($context), 'wrong-token') && ! str_contains(json_encode($context), TEST_VERIFY_TOKEN));
});

it('rejects a mode other than subscribe with 403', function () {
    $this->get(verifyUrl(['hub.mode' => 'unsubscribe', 'hub.verify_token' => TEST_VERIFY_TOKEN, 'hub.challenge' => '123']))
        ->assertForbidden();
});

it('rejects missing parameters with 400', function (array $params) {
    $this->get(verifyUrl($params))->assertStatus(400);
})->with([
    'no mode' => [['hub.verify_token' => TEST_VERIFY_TOKEN, 'hub.challenge' => '123']],
    'no token' => [['hub.mode' => 'subscribe', 'hub.challenge' => '123']],
    'no challenge' => [['hub.mode' => 'subscribe', 'hub.verify_token' => TEST_VERIFY_TOKEN]],
    'nothing at all' => [[]],
]);

it('only accepts the dotted names Meta uses, not PHP style underscores', function () {
    $this->get(VERIFY_URL.'?hub_mode=subscribe&hub_verify_token='.TEST_VERIFY_TOKEN.'&hub_challenge=123')->assertStatus(400);
});

it('rejects repeated parameters as ambiguous', function () {
    $this->get(VERIFY_URL.'?hub.mode=subscribe&hub.mode=subscribe&hub.verify_token='.TEST_VERIFY_TOKEN.'&hub.challenge=123')->assertStatus(400);
});

it('refuses to echo unsafe challenge values', function (string $challenge) {
    $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => TEST_VERIFY_TOKEN, 'hub.challenge' => $challenge]))->assertStatus(400);
})->with([
    'html' => ['<script>alert(1)</script>'],
    'too long' => [str_repeat('9', 257)],
    'empty' => [''],
]);

it('handles tokens with special characters', function () {
    config(['services.whatsapp.verify_token' => 'a+b c/d=e&f']);

    $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => 'a+b c/d=e&f', 'hub.challenge' => '42']))
        ->assertOk()->assertSeeText('42');
});

it('answers 503 when no verify token is configured', function (?string $configured) {
    config(['services.whatsapp.verify_token' => $configured]);

    $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => '', 'hub.challenge' => '123']))->assertStatus(503);
})->with(['missing' => [null], 'empty' => ['']]);

it('is rate limited against token guessing', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => 'guess-'.$i, 'hub.challenge' => '1']));
    }

    $this->get(verifyUrl(['hub.mode' => 'subscribe', 'hub.verify_token' => TEST_VERIFY_TOKEN, 'hub.challenge' => '1']))->assertStatus(429);
});
