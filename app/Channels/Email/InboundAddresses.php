<?php

namespace App\Channels\Email;

use App\Tenancy\Business;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Creates, replaces and finds forwarding addresses (decision D15: a random part nobody can guess). */
class InboundAddresses
{
    public function active(Business $business): ?InboundEmailAddress
    {
        return InboundEmailAddress::query()->where('business_id', $business->id)->where('is_active', true)->first();
    }

    /** The active address, created if missing. With $rotate, the old one stops working and a new one is made. */
    public function ensure(Business $business, bool $rotate = false): InboundEmailAddress
    {
        return DB::transaction(function () use ($business, $rotate): InboundEmailAddress {
            Business::query()->whereKey($business->id)->lockForUpdate()->first();
            $current = $this->active($business);
            if ($current !== null && ! $rotate) {
                return $current;
            }
            $current?->forceFill(['is_active' => false, 'rotated_at' => now()])->save();

            return InboundEmailAddress::create(['business_id' => $business->id, 'address' => $this->newAddress($business), 'is_active' => true]);
        });
    }

    /** The active address for one of the recipients, if any. */
    public function match(array $recipients): ?InboundEmailAddress
    {
        $addresses = array_values(array_unique(array_filter(array_map([self::class, 'bare'], $recipients))));

        return $addresses === [] ? null
            : InboundEmailAddress::query()->whereIn('address', $addresses)->where('is_active', true)->first();
    }

    /** "Name <a@b.c>" → "a@b.c", lower case. */
    public static function bare(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $address = preg_match('/<([^>]+)>/', $value, $m) ? $m[1] : $value;
        $address = strtolower(trim($address));

        return filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : null;
    }

    private function newAddress(Business $business): string
    {
        $base = rtrim(substr($business->slug, 0, 50), '-');
        do {
            $address = $base.'-'.strtolower(Str::random(6)).'@'.config('services.inbound_email.domain');
        } while (InboundEmailAddress::query()->where('address', $address)->exists());

        return $address;
    }
}
