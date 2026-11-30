<?php

namespace App\Channels\Email;

use App\Webhooks\WebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use UnexpectedValueException;

/**
 * A stored "email received" notification from Resend: fetch the email, find whose
 * address it was sent to, keep a Gmail confirmation code, skip duplicates, turn it
 * into short plain text and queue it for Chévere IA Agents.
 */
class InboundEmailProcessor
{
    public function __construct(private ResendReceivingClient $resend, private InboundAddresses $addresses) {}

    public function process(WebhookEvent $event): void
    {
        $data = $event->payload['data'] ?? null;
        $emailId = is_array($data) ? ($data['email_id'] ?? $data['email']['id'] ?? null) : null;
        if (! is_string($emailId) || $emailId === '') {
            throw new UnexpectedValueException('Inbound email notification without an email id.');
        }
        if (InboundEmail::query()->where('provider_email_id', $emailId)->exists()) {
            return; // already handled (Resend sent the notification twice)
        }

        $email = $this->resend->get($emailId);
        $headers = array_change_key_case(is_array($email['headers'] ?? null) ? $email['headers'] : [], CASE_LOWER);
        // Auto-forwarded mail keeps the original "To", so the envelope recipients matter too.
        $recipients = array_merge((array) ($email['to'] ?? []), (array) ($email['cc'] ?? []), (array) ($email['received_for'] ?? []),
            (array) ($headers['x-forwarded-to'] ?? []), (array) ($headers['delivered-to'] ?? []));
        $address = $this->addresses->match($recipients);
        $receivedAt = $this->date($email['created_at'] ?? null) ?? now();

        if ($address === null) {
            InboundEmail::create(['provider_email_id' => $emailId, 'webhook_event_id' => $event->id, 'status' => InboundEmail::REJECTED,
                'sender_domain' => $this->domain($email['from'] ?? null), 'received_at' => $receivedAt]);
            Log::notice('Inbound email for an unknown address rejected.', ['webhook_event_id' => $event->id]);

            return;
        }

        $from = InboundAddresses::bare($email['from'] ?? null);
        $subject = is_string($email['subject'] ?? null) ? $email['subject'] : '';
        $text = is_string($email['text'] ?? null) && trim($email['text']) !== '' ? EmailText::tidy($email['text']) : EmailText::fromHtml((string) ($email['html'] ?? ''));

        if (GmailConfirmation::matches($from, $subject)) {
            DB::transaction(function () use ($address, $text, $email, $emailId, $event, $receivedAt, $from): void {
                $address->forceFill(['gmail_confirmation' => GmailConfirmation::extract($text."\n".($email['html'] ?? '')), 'gmail_confirmation_at' => now(), 'last_email_at' => now()])->save();
                InboundEmail::create(['business_id' => $address->business_id, 'address_id' => $address->id, 'provider_email_id' => $emailId,
                    'webhook_event_id' => $event->id, 'status' => InboundEmail::GMAIL_CONFIRMATION, 'sender_domain' => $this->domain($from), 'received_at' => $receivedAt]);
            });

            return;
        }

        $messageId = is_string($email['message_id'] ?? null) ? mb_substr($email['message_id'], 0, 500) : null;
        if ($messageId !== null && InboundEmail::query()->where('business_id', $address->business_id)->where('message_id', $messageId)->exists()) {
            return; // the same email forwarded twice
        }

        $fromName = preg_match('/^\s*"?([^"<]+?)"?\s*<[^>]+>/', (string) ($email['from'] ?? ''), $n) ? trim($n[1]) : null;
        $date = $this->date($headers['date'] ?? null);
        $forwarded = isset($headers['x-forwarded-to']) || isset($headers['x-forwarded-for']);
        if (($block = EmailText::forwardedBlock($text)) !== null) {
            $forwarded = true;
            $from = $block['from'] ?? $from;
            $fromName = $block['from_name'] ?? $fromName;
            $subject = $block['subject'] ?? preg_replace('/^\s*(fwd?|rv|reenv(?:iado)?)\s*:\s*/iu', '', $subject);
            $date = $this->date($block['date']) ?? $date;
            $text = $block['body'];
        }
        $limited = EmailText::limit(EmailText::withoutQuotedReplies($text), (int) config('services.inbound_email.max_text_chars'));
        $attachments = collect((array) ($email['attachments'] ?? []))->filter(fn (mixed $a): bool => is_array($a))->take(50)
            ->map(fn (array $a): array => ['filename' => mb_substr((string) ($a['filename'] ?? 'attachment'), 0, 255),
                'content_type' => mb_substr((string) ($a['content_type'] ?? 'application/octet-stream'), 0, 100), 'size' => max(0, (int) ($a['size'] ?? 0))])
            ->values()->all();

        $content = [
            'from' => $from ?? 'unknown@unknown.invalid',
            'from_name' => $fromName !== null ? mb_substr($fromName, 0, 200) : null,
            'subject' => mb_substr(trim((string) $subject), 0, 500),
            'received_at' => ($date ?? $receivedAt)->toIso8601String(),
            'received_at_source' => $date !== null ? 'header' : 'provider',
            'text' => $limited['text'],
            'text_truncated' => $limited['truncated'],
            'original_length' => $limited['original_length'],
            'forwarded' => $forwarded,
            'attachments' => $attachments,
        ];

        $stored = DB::transaction(function () use ($address, $emailId, $event, $messageId, $from, $content, $attachments, $receivedAt): InboundEmail {
            $address->forceFill(['last_email_at' => now()])->save();

            return InboundEmail::create(['business_id' => $address->business_id, 'address_id' => $address->id, 'provider_email_id' => $emailId,
                'webhook_event_id' => $event->id, 'message_id' => $messageId, 'status' => InboundEmail::PENDING, 'sender_domain' => $this->domain($from),
                'text_length' => $content['original_length'], 'attachments' => count($attachments), 'content' => $content,
                'next_attempt_at' => now(), 'received_at' => $receivedAt]);
        });
        DeliverInboundEmail::dispatch($stored->id)->afterCommit();
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function domain(mixed $from): ?string
    {
        $address = InboundAddresses::bare($from);

        return $address === null ? null : substr($address, strrpos($address, '@') + 1);
    }
}
