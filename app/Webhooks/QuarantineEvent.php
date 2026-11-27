<?php

namespace App\Webhooks;

use RuntimeException;

/** Thrown when an event cannot be safely assigned to a business. */
class QuarantineEvent extends RuntimeException
{
    /** @param list<string> $problems */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode('; ', $problems));
    }
}
