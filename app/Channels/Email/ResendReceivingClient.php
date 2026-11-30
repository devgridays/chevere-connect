<?php

namespace App\Channels\Email;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Reads a received email from Resend (GET /emails/receiving/{id}). The webhook itself carries no text. */
class ResendReceivingClient
{
    /** @return array<string, mixed> */
    public function get(string $emailId): array
    {
        $key = config('services.inbound_email.api_key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Resend API key for inbound email is not configured.');
        }
        if (preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $emailId) !== 1) {
            throw new RuntimeException('Unexpected Resend email id.');
        }
        $response = Http::withToken($key)->acceptJson()->connectTimeout(5)->timeout(20)
            ->get(rtrim((string) config('services.inbound_email.api_url'), '/').'/emails/receiving/'.$emailId);
        if (! $response->successful()) {
            throw new RuntimeException('Resend answered '.$response->status().' for a received email.');
        }
        $data = $response->json();
        if (! is_array($data)) {
            throw new RuntimeException('Resend sent an unexpected answer for a received email.');
        }

        return $data;
    }
}
