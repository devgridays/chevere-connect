<?php

namespace App\Channels\WhatsApp\Http;

use App\Http\Controllers\Controller;
use App\Support\Http\RawQuery;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * GET /api/webhooks/whatsapp: Meta's webhook verification handshake.
 *
 * Meta calls this once when the callback URL is saved, with hub.mode=subscribe,
 * hub.verify_token (the value we configured) and hub.challenge. We answer with
 * the challenge as plain text only when the mode and token match.
 */
class WebhookVerificationController extends Controller
{
    /** Meta sends a numeric challenge; allow a safe, short set of characters. */
    private const CHALLENGE_PATTERN = '/\A[A-Za-z0-9._~-]{1,256}\z/';

    public function __invoke(Request $request): Response
    {
        $expected = config('services.whatsapp.verify_token');
        if (! is_string($expected) || $expected === '') {
            Log::warning('WhatsApp webhook verification attempted but WHATSAPP_VERIFY_TOKEN is not configured.');

            return $this->plain('Webhook verification is not configured.', 503);
        }

        $mode = RawQuery::one($request, 'hub.mode');
        $token = RawQuery::one($request, 'hub.verify_token');
        $challenge = RawQuery::one($request, 'hub.challenge');

        if ($mode === null || $token === null || $challenge === null || ! preg_match(self::CHALLENGE_PATTERN, $challenge)) {
            return $this->plain('Invalid verification request.', 400);
        }

        // Constant-time comparison; never log the received or expected token.
        if ($mode !== 'subscribe' || ! hash_equals($expected, $token)) {
            Log::notice('WhatsApp webhook verification rejected.', ['reason' => $mode !== 'subscribe' ? 'mode' : 'token', 'ip' => $request->ip()]);

            return $this->plain('Verification failed.', 403);
        }

        return $this->plain($challenge, 200);
    }

    private function plain(string $body, int $status): Response
    {
        return response($body, $status, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
        ]);
    }
}
