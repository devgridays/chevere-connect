<?php

namespace App\Channels\Outbound;

/**
 * Provider boundary for sending. Implementations never throw for provider or
 * network problems: they return a SendResult. They never log tokens or bodies.
 */
interface MessageSender
{
    public function sendText(OutboundText $message, string $accessToken): SendResult;
}
