<?php

namespace App\Channels\Email;

/**
 * When a client adds the forwarding address in Gmail, Gmail sends a confirmation
 * code to it. We keep the code for the dashboard and never pass the message on.
 */
class GmailConfirmation
{
    public static function matches(?string $from, ?string $subject): bool
    {
        return $from === 'forwarding-noreply@google.com'
            || (is_string($subject) && preg_match('/Gmail Forwarding Confirmation|Confirmaci[oó]n de reenv[ií]o de Gmail/iu', $subject) === 1);
    }

    /** @return array{code: ?string, link: ?string} */
    public static function extract(string $text): array
    {
        $code = preg_match('/(?:Confirmation code|C[oó]digo de confirmaci[oó]n)\s*:\s*(\d{6,12})/iu', $text, $m) ? $m[1] : null;
        $link = preg_match('#https://mail(?:-settings)?\.google\.com/mail/[^\s<>"]+#', $text, $l) ? $l[0] : null;

        return ['code' => $code, 'link' => $link];
    }
}
