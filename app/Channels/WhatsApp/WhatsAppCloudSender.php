<?php

namespace App\Channels\WhatsApp;

use App\Channels\Outbound\MessageSender;
use App\Channels\Outbound\OutboundText;
use App\Channels\Outbound\SendResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends text through Meta's WhatsApp Cloud API:
 * POST {graph_url}/{version}/{phone_number_id}/messages
 *
 * Outcome mapping (no retries here, ever):
 *  - 2xx with messages[0].id → accepted
 *  - 4xx (bad request, auth, window, rate limit) → failed (not sent)
 *  - 5xx, timeouts, connection drops → uncertain (may or may not have been sent)
 */
class WhatsAppCloudSender implements MessageSender
{
    public function sendText(OutboundText $message, string $accessToken): SendResult
    {
        $url = rtrim((string) config('services.whatsapp.graph_url'), '/').'/'.config('services.whatsapp.graph_version').'/'.$message->connectionExternalId.'/messages';

        try {
            $response = Http::withToken($accessToken)
                ->acceptJson()
                ->connectTimeout((int) config('services.whatsapp.connect_timeout'))
                ->timeout((int) config('services.whatsapp.timeout'))
                ->withoutRedirecting()
                ->post($url, [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $message->recipientExternalId,
                    'type' => 'text',
                    'text' => ['preview_url' => false, 'body' => $message->body],
                ]);
        } catch (ConnectionException $exception) {
            return SendResult::uncertain('network', 'No response from WhatsApp (timeout or connection lost); it may or may not have been sent.');
        } catch (Throwable $exception) {
            return SendResult::uncertain('client', 'Unexpected error while sending: '.class_basename($exception));
        }

        if ($response->successful()) {
            $id = $response->json('messages.0.id');

            return is_string($id) && $id !== ''
                ? SendResult::accepted($id)
                : SendResult::uncertain('no_message_id', 'WhatsApp answered '.$response->status().' without a message ID.');
        }

        $error = $response->json('error');
        $metaCode = is_array($error) && isset($error['code']) ? (string) $error['code'] : null;
        $detail = is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'HTTP '.$response->status();

        if ($response->serverError()) {
            return SendResult::uncertain('http_'.$response->status(), 'WhatsApp server error: '.$detail);
        }

        return SendResult::failed($metaCode !== null ? 'meta_'.$metaCode : 'http_'.$response->status(), $detail);
    }
}
