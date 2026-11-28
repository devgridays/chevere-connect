<?php

namespace App\Channels;

use RuntimeException;

/** A registry rule was broken; $reason is a stable code for API responses. */
class ChannelRegistryException extends RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
