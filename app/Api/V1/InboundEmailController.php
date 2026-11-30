<?php

namespace App\Api\V1;

use App\Audit\AuditLog;
use App\Channels\Email\InboundAddresses;
use App\Channels\Email\InboundEmail;
use App\Channels\Email\InboundEmailAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GET /api/v1/businesses/{slug}/inbound-email   businesses:read
 * PUT /api/v1/businesses/{slug}/inbound-email   channels:write  (creates the address; {"rotate": true} replaces it)
 */
class InboundEmailController extends ApiController
{
    public function show(Request $request, string $slug, InboundAddresses $addresses): JsonResponse
    {
        $address = $addresses->active($this->business($request, $slug));

        return response()->json(['data' => $address === null ? null : $this->resource($address)]);
    }

    public function upsert(Request $request, string $slug, InboundAddresses $addresses): JsonResponse
    {
        $business = $this->business($request, $slug);
        $rotate = (bool) ($request->validate(['rotate' => ['sometimes', 'boolean']])['rotate'] ?? false);
        $before = $addresses->active($business);
        $address = $addresses->ensure($business, $rotate);
        if ($before?->id !== $address->id) {
            AuditLog::record($this->client($request), $before === null ? 'inbound_email.address_created' : 'inbound_email.address_rotated', $business->id);
        }

        return response()->json(['data' => $this->resource($address)], $before === null ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function resource(InboundEmailAddress $address): array
    {
        $received = InboundEmail::query()->where('address_id', $address->id)
            ->whereIn('status', [InboundEmail::PENDING, InboundEmail::WAITING, InboundEmail::DELIVERED, InboundEmail::FAILED, InboundEmail::EXPIRED]);
        $confirmation = $address->gmail_confirmation;

        return [
            'address' => $address->address,
            'is_active' => $address->is_active,
            'created_at' => $address->created_at?->toIso8601String(),
            // Gmail sends a code when the client adds the address; it stops mattering once emails arrive.
            'gmail_confirmation' => $confirmation === null ? null : ['code' => $confirmation['code'] ?? null, 'link' => $confirmation['link'] ?? null,
                'received_at' => $address->gmail_confirmation_at?->toIso8601String()],
            'emails_received' => (clone $received)->count(),
            'last_email_at' => ($last = (clone $received)->max('received_at')) === null ? null : Carbon::parse($last)->toIso8601String(),
        ];
    }
}
