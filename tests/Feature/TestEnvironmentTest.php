<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

it('runs against the PostgreSQL test database, never the app database', function () {
    expect(DB::connection()->getDriverName())->toBe('pgsql')
        ->and(DB::connection()->getDatabaseName())->toBe('chevere_connect_test');
});

it('blocks real outbound HTTP calls during tests', function () {
    Http::get('https://graph.facebook.com/v25.0/me');
})->throws(StrayRequestException::class);
