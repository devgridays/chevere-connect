<?php

namespace App\Api\V1;

use App\Channels\ChannelConnection;
use App\Channels\ChannelRegistry;
use App\Channels\ChannelRegistryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * PUT /api/v1/businesses/{slug}/channels/whatsapp  channels:write
 * Registers or updates the business's WhatsApp number. access_token is
 * write-only: stored encrypted in Connect, never returned or logged.
 */
class WhatsAppChannelController extends ApiController
{
    public function upsert(Request $request, string $slug, ChannelRegistry $registry): JsonResponse
    {
        $business = $this->business($request, $slug);
        $input = $request->validate([
            'phone_number_id' => ['required', 'string', 'regex:/\A[0-9]{5,64}\z/'],
            'waba_id' => ['required', 'string', 'regex:/\A[0-9]{5,64}\z/'],
            'display_phone' => ['nullable', 'string', 'regex:/\A[0-9]{7,15}\z/'],
            'label' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'response_mode' => ['sometimes', Rule::in([ChannelConnection::MODE_MANUAL, ChannelConnection::MODE_STATIC])],
            'welcome_message' => ['sometimes', 'nullable', 'string', 'max:4096'],
            'access_token' => ['sometimes', 'nullable', 'string', 'min:20', 'max:2048'],
            'token_expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $token = filled($input['access_token'] ?? null) ? trim($input['access_token']) : null;
        unset($input['access_token']);

        try {
            $registry->upsertWhatsApp($this->client($request), $business, $input, $token,
                filled($input['token_expires_at'] ?? null) ? Carbon::parse($input['token_expires_at']) : null);
        } catch (ChannelRegistryException $exception) {
            return response()->json(['error' => $exception->reason, 'message' => $exception->getMessage()], $exception->reason === 'number_taken' ? 409 : 422);
        }

        return response()->json(['data' => $this->businessResource($business->refresh())]);
    }
}
