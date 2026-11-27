<?php

namespace App\Channels\WhatsApp\Http;

use App\Http\Controllers\Controller;
use App\Webhooks\WebhookInbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * POST /api/webhooks/whatsapp: notifications from Meta Cloud API.
 *
 * 1. Check X-Hub-Signature-256 (HMAC SHA-256 of the raw body with the app secret).
 * 2. Store the event in the durable inbox (encrypted).
 * 3. Answer 200; processing happens in a queued job.
 * Nothing is stored for unsigned or badly signed requests.
 */
class WebhookReceiveController extends Controller
{
    public function __invoke(Request $request, WebhookInbox $inbox): JsonResponse
    {
        $secret = config('services.whatsapp.app_secret');
        if (! is_string($secret) || $secret === '') {
            Log::warning('WhatsApp webhook received but WHATSAPP_APP_SECRET is not configured.');

            return response()->json(['error' => 'not_configured'], 503);
        }

        $raw = $request->getContent();
        if (strlen($raw) > (int) config('webhooks.max_body_bytes')) {
            return response()->json(['error' => 'too_large'], 413);
        }

        $header = $request->header('X-Hub-Signature-256');
        if (! is_string($header) || ! str_starts_with($header, 'sha256=')) {
            return response()->json(['error' => 'missing_signature'], 401);
        }
        $expected = 'sha256='.hash_hmac('sha256', $raw, $secret);
        if (! hash_equals($expected, strtolower($header))) {
            Log::notice('WhatsApp webhook signature rejected.', ['ip' => $request->ip(), 'bytes' => strlen($raw)]);

            return response()->json(['error' => 'invalid_signature'], 403);
        }

        try {
            $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['error' => 'invalid_json'], 400);
        }
        if (! is_array($payload) || array_is_list($payload)) {
            return response()->json(['error' => 'invalid_json'], 400);
        }

        $event = $inbox->receive('whatsapp', $raw, $payload);
        Log::info('WhatsApp webhook stored.', ['webhook_event_id' => $event->id]);

        return response()->json(['status' => 'received']);
    }
}
