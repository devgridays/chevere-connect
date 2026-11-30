<?php

namespace App\Channels\Email\Http;

use App\Channels\Email\SvixSignature;
use App\Http\Controllers\Controller;
use App\Webhooks\WebhookInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * POST /api/webhooks/resend/inbound: Resend says an email arrived at one of our addresses.
 * 1. Check the Svix signature on the raw body (5 minute window).
 * 2. Store the notification in the durable inbox (encrypted); a queued job does the rest.
 * The notification has no email text; the job fetches it from Resend.
 */
class ResendInboundController extends Controller
{
    public function __invoke(Request $request, WebhookInbox $inbox): JsonResponse
    {
        $secret = config('services.inbound_email.webhook_secret');
        if (! is_string($secret) || $secret === '') {
            Log::warning('Resend inbound webhook received but RESEND_INBOUND_WEBHOOK_SECRET is not configured.');

            return response()->json(['error' => 'not_configured'], 503);
        }
        $raw = $request->getContent();
        if (strlen($raw) > (int) config('webhooks.max_body_bytes')) {
            return response()->json(['error' => 'too_large'], 413);
        }
        $check = SvixSignature::verify($secret, $request->header('svix-id'), $request->header('svix-timestamp'), $request->header('svix-signature'), $raw);
        if ($check !== 'ok') {
            Log::notice('Resend inbound webhook signature rejected.', ['reason' => $check, 'ip' => $request->ip()]);

            return response()->json(['error' => 'invalid_signature'], 401);
        }
        try {
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['error' => 'invalid_json'], 400);
        }
        if (! is_array($payload) || array_is_list($payload)) {
            return response()->json(['error' => 'invalid_json'], 400);
        }
        if (! in_array($payload['type'] ?? null, ['email.received', 'inbox.email.received'], true)) {
            return response()->json(['status' => 'ignored']);
        }

        $event = $inbox->receive('resend_inbound', $raw, $payload);
        Log::info('Inbound email notification stored.', ['webhook_event_id' => $event->id]);

        return response()->json(['status' => 'received']);
    }
}
