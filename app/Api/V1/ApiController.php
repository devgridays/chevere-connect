<?php

namespace App\Api\V1;

use App\Api\ApiClient;
use App\Http\Controllers\Controller;
use App\Tenancy\Business;
use Illuminate\Http\Request;

/**
 * Base for v1 controllers: the calling client, and the business it asked for
 * (404 when the business does not exist or the client may not see it, so
 * other businesses are not revealed).
 */
abstract class ApiController extends Controller
{
    protected function client(Request $request): ApiClient
    {
        return $request->attributes->get(ApiClient::class);
    }

    protected function business(Request $request, string $slug): Business
    {
        $business = Business::query()->firstWhere('slug', $slug);
        abort_if($business === null || ! $this->client($request)->mayAccess($business), 404, 'Business not found.');

        return $business;
    }

    /** @return array<string, mixed> */
    protected function businessResource(Business $business): array
    {
        $business->loadMissing('channelConnections.activeAccessToken');

        return [
            'slug' => $business->slug,
            'name' => $business->name,
            'is_active' => $business->is_active,
            'timezone' => $business->timezone,
            'business_hours' => $business->business_hours,
            'after_hours_message' => $business->after_hours_message,
            'open_now' => $business->isOpen(),
            'channels' => $business->channelConnections->map(fn ($connection) => [
                'provider' => $connection->provider,
                'phone_number_id' => $connection->external_id,
                'waba_id' => $connection->account_id,
                'display_phone' => $connection->display_phone,
                'label' => $connection->label,
                'is_active' => $connection->is_active,
                'response_mode' => $connection->response_mode,
                'welcome_message' => $connection->welcome_message,
                'token' => match (true) {
                    $connection->activeAccessToken === null => ['state' => 'missing'],
                    $connection->activeAccessToken->isExpired() => ['state' => 'expired', 'expires_at' => $connection->activeAccessToken->expires_at?->toIso8601String()],
                    default => ['state' => 'ok', 'hint' => $connection->activeAccessToken->hint(), 'expires_at' => $connection->activeAccessToken->expires_at?->toIso8601String()],
                },
            ])->values()->all(),
        ];
    }
}
