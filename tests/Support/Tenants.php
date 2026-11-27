<?php

namespace Tests\Support;

use App\Channels\ChannelConnection;
use App\Tenancy\Business;

/** Synthetic tenants for tests. IDs match tests/Fixtures/whatsapp/*.json. */
final class Tenants
{
    public const FIXTURE_WABA = '100000000000001';

    public const FIXTURE_PHONE_NUMBER_ID = '200000000000001';

    public static function connection(string $slug = 'chevere-ia', string $phoneNumberId = self::FIXTURE_PHONE_NUMBER_ID, string $waba = self::FIXTURE_WABA, bool $active = true): ChannelConnection
    {
        $business = Business::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return ChannelConnection::create(['business_id' => $business->id, 'provider' => 'whatsapp', 'external_id' => $phoneNumberId,
            'account_id' => $waba, 'label' => 'Test', 'is_active' => $active]);
    }
}
