<?php

use App\Channels\ChannelConnection;
use App\Channels\ChannelCredential;
use App\Tenancy\Business;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

const SYNTHETIC_TOKEN = 'EAAsyntheticTOKENforTESTSonly0000000000001';
const SYNTHETIC_TOKEN_2 = 'EAAsyntheticTOKENforTESTSonly0000000000002';

function setupArgs(array $overrides = []): array
{
    return array_merge(['--business' => 'chevere-ia', '--business-name' => 'Chévere IA', '--phone-number-id' => '200000000000001',
        '--waba-id' => '100000000000001', '--display-phone' => '15550000000', '--label' => 'Sandbox'], $overrides);
}

it('registers a business, its number and an encrypted token typed at a hidden prompt', function () {
    Log::spy();

    $this->artisan('connect:setup-whatsapp-channel', setupArgs())
        ->expectsQuestion('Meta access token (hidden)', SYNTHETIC_TOKEN)
        ->expectsOutputToContain('Registered WhatsApp number 200000000000001 for chevere-ia')
        ->doesntExpectOutputToContain(SYNTHETIC_TOKEN)
        ->assertSuccessful();

    $connection = ChannelConnection::sole();
    expect($connection->business->name)->toBe('Chévere IA')
        ->and($connection->account_id)->toBe('100000000000001')
        ->and($connection->activeAccessToken->secret)->toBe(SYNTHETIC_TOKEN);

    // Encrypted at rest, hidden from arrays and JSON, never logged.
    expect(DB::table('channel_credentials')->value('secret'))->not->toContain(SYNTHETIC_TOKEN)
        ->and(json_encode($connection->activeAccessToken))->not->toContain(SYNTHETIC_TOKEN)
        ->and(json_encode($connection->load('credentials')->toArray()))->not->toContain(SYNTHETIC_TOKEN);
    Log::shouldNotHaveReceived('info', fn ($m, $c = []) => str_contains($m.json_encode($c), SYNTHETIC_TOKEN));
});

it('rotates the token: the old one is revoked, only one stays active', function () {
    $this->artisan('connect:setup-whatsapp-channel', setupArgs())->expectsQuestion('Meta access token (hidden)', SYNTHETIC_TOKEN)->assertSuccessful();
    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--token-expires' => '2027-01-31']))
        ->expectsQuestion('Meta access token (hidden)', SYNTHETIC_TOKEN_2)->expectsOutputToContain('Updated')->assertSuccessful();

    $connection = ChannelConnection::sole();
    expect(ChannelCredential::count())->toBe(2)
        ->and(ChannelCredential::whereNull('revoked_at')->count())->toBe(1)
        ->and($connection->activeAccessToken->secret)->toBe(SYNTHETIC_TOKEN_2)
        ->and($connection->activeAccessToken->expires_at->toDateString())->toBe('2027-01-31');
});

it('the database allows only one active token per number', function () {
    $this->artisan('connect:setup-whatsapp-channel', setupArgs())->expectsQuestion('Meta access token (hidden)', SYNTHETIC_TOKEN)->assertSuccessful();

    expect(fn () => ChannelConnection::sole()->credentials()->create(['kind' => 'access_token', 'secret' => SYNTHETIC_TOKEN_2]))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('refuses to move a number to another business', function () {
    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--without-token' => true]))->assertSuccessful();

    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--business' => 'acme', '--business-name' => 'Acme', '--without-token' => true]))
        ->expectsOutputToContain('already belongs to another business')->assertFailed();
    expect(Business::count())->toBe(1);
});

it('validates its input and never asks for a token without a terminal', function () {
    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--phone-number-id' => 'abc']))->assertFailed();
    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--business' => 'Not A Slug']))->assertFailed();
    $this->artisan('connect:setup-whatsapp-channel', setupArgs(['--business' => 'new-one', '--business-name' => null, '--without-token' => true]))
        ->expectsOutputToContain('--business-name')->assertFailed();
    $this->artisan('connect:setup-whatsapp-channel', setupArgs())->expectsQuestion('Meta access token (hidden)', 'short')->assertFailed();
    expect(ChannelConnection::count())->toBe(0);
});

it('lists channels with token status but never the token', function () {
    $this->artisan('connect:setup-whatsapp-channel', setupArgs())->expectsQuestion('Meta access token (hidden)', SYNTHETIC_TOKEN)->assertSuccessful();

    // Read the whole table at once (one table row holds several of the values checked).
    Artisan::call('connect:channels');
    $output = Artisan::output();

    expect($output)->toContain('chevere-ia')->toContain('200000000000001')->toContain('100000000000001')
        ->toContain('ok …0001')->not->toContain(SYNTHETIC_TOKEN);
});
