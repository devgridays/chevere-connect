<?php

namespace App\Channels\Email;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends a received email to Chévere IA Agents as a signed event
 * (chevere-agents docs/EVENT_CONTRACTS.md, header X-Chevere-Signature).
 */
class AgentsEvents
{
    /** Minutes to wait before each retry; after the last one the email is marked failed. */
    public const RETRY_MINUTES = [1, 5, 30, 120, 360];

    public static function configured(): bool
    {
        return filled(config('services.agents.events_url')) && filled(config('services.agents.event_secret'));
    }

    /** @return array<string, mixed> */
    public static function event(InboundEmail $email, string $workspaceId): array
    {
        return [
            'schema_version' => '1',
            'event_id' => 'evt_'.$email->id,
            'event_type' => 'email.received',
            'occurred_at' => $email->received_at->utc()->toIso8601String(),
            'correlation_id' => 'cor_'.$email->id,
            'workspace_id' => $workspaceId,
            'connection_id' => 'inb_'.$email->address_id,
            'provider' => 'resend_inbound',
            'provider_message_id' => $email->provider_email_id,
            'thread_id' => null,
            'email' => $email->content,
        ];
    }

    public static function signature(string $secret, string $body, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    /** @return 'accepted'|'retry'|'rejected' */
    public function send(InboundEmail $email, string $workspaceId, ?string &$error = null): string
    {
        $body = json_encode(self::event($email, $workspaceId), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        try {
            $response = Http::withHeaders(['X-Chevere-Signature' => self::signature((string) config('services.agents.event_secret'), $body, time())])
                ->withBody($body, 'application/json')->acceptJson()->connectTimeout(5)->timeout((int) config('services.agents.timeout'))
                ->post((string) config('services.agents.events_url'));
        } catch (Throwable $exception) {
            $error = 'Agents unreachable: '.class_basename($exception);

            return 'retry';
        }
        if (in_array($response->status(), [200, 202], true)) {
            return 'accepted';
        }
        $error = 'Agents answered '.$response->status().': '.mb_substr((string) ($response->json('error') ?? ''), 0, 100);
        if (in_array($response->status(), [400, 401, 403, 413, 422], true)) {
            Log::error('Agents refused an inbound email event.', ['inbound_email_id' => $email->id, 'status' => $response->status()]);

            return 'rejected';
        }

        return 'retry';
    }
}
