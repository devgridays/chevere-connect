<?php

namespace App\Channels\Email;

/**
 * Resend signs webhooks the Svix way: HMAC SHA-256 of "{svix-id}.{svix-timestamp}.{raw body}"
 * with the base64 key after "whsec_"; svix-signature holds one or more "v1,<base64>" values.
 */
class SvixSignature
{
    public const TOLERANCE_SECONDS = 300;

    /** @return 'ok'|'missing'|'expired'|'invalid' */
    public static function verify(string $secret, ?string $id, ?string $timestamp, ?string $signatures, string $rawBody, ?int $now = null): string
    {
        if ($id === null || $id === '' || $timestamp === null || $signatures === null || $signatures === '' || ! ctype_digit($timestamp)) {
            return 'missing';
        }
        if (abs(($now ?? time()) - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return 'expired';
        }
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);
        if ($key === false || $key === '') {
            return 'invalid';
        }
        $expected = base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", $key, true));
        foreach (preg_split('/\s+/', trim($signatures)) ?: [] as $candidate) {
            [$version, $value] = array_pad(explode(',', $candidate, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $value)) {
                return 'ok';
            }
        }

        return 'invalid';
    }

    /** For tests and local simulations: the header value Resend would send. */
    public static function sign(string $secret, string $id, int $timestamp, string $rawBody): string
    {
        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$rawBody}", (string) $key, true));
    }
}
