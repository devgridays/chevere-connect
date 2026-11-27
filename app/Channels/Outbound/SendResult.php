<?php

namespace App\Channels\Outbound;

/**
 * What a provider said about one send:
 *  - accepted: the provider took it (has a provider message ID);
 *  - failed: definitely not sent (provider refused it);
 *  - uncertain: timeout or provider error after the request may have arrived.
 */
final readonly class SendResult
{
    public const ACCEPTED = 'accepted';

    public const FAILED = 'failed';

    public const UNCERTAIN = 'uncertain';

    private function __construct(
        public string $outcome,
        public ?string $providerMessageId = null,
        public ?string $errorCode = null,
        public ?string $errorDetail = null,
    ) {}

    public static function accepted(string $providerMessageId): self
    {
        return new self(self::ACCEPTED, $providerMessageId);
    }

    public static function failed(string $code, string $detail): self
    {
        return new self(self::FAILED, null, mb_substr($code, 0, 32), mb_substr($detail, 0, 255));
    }

    public static function uncertain(string $code, string $detail): self
    {
        return new self(self::UNCERTAIN, null, mb_substr($code, 0, 32), mb_substr($detail, 0, 255));
    }
}
