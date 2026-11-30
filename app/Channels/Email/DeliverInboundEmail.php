<?php

namespace App\Channels\Email;

use App\Tenancy\Business;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * Hands one received email to Agents. On success the text is removed from Connect (D16).
 * Retries after 1, 5 and 30 minutes, 2 and 6 hours (connect:deliver-inbound-emails), then failed.
 */
class DeliverInboundEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $inboundEmailId) {}

    public function handle(AgentsEvents $agents): void
    {
        $email = DB::transaction(function (): ?InboundEmail {
            $email = InboundEmail::query()->lockForUpdate()->find($this->inboundEmailId);
            if ($email === null || ! in_array($email->status, [InboundEmail::PENDING, InboundEmail::WAITING], true) || $email->content === null
                || ($email->next_attempt_at !== null && $email->next_attempt_at->isFuture())) {
                return null;
            }
            // Claim it: a second worker sees a later next_attempt_at and leaves it alone.
            $email->forceFill(['next_attempt_at' => now()->addMinutes(10)])->save();

            return $email;
        });
        if ($email === null) {
            return;
        }
        if (! AgentsEvents::configured()) {
            $email->forceFill(['status' => InboundEmail::WAITING, 'next_attempt_at' => now()->addMinutes(30), 'last_error' => 'Agents is not configured yet.'])->save();

            return;
        }

        $workspace = Business::query()->whereKey($email->business_id)->value('slug');
        $error = null;
        $result = $agents->send($email, (string) $workspace, $error);
        if ($result === 'accepted') {
            $email->forceFill(['status' => InboundEmail::DELIVERED, 'delivered_at' => now(), 'content' => null, 'content_cleared_at' => now(),
                'next_attempt_at' => null, 'last_error' => null, 'delivery_attempts' => $email->delivery_attempts + 1])->save();

            return;
        }
        $attempts = $email->delivery_attempts + 1;
        $retryIn = AgentsEvents::RETRY_MINUTES[$attempts - 1] ?? null;
        $failed = $result === 'rejected' || $retryIn === null;
        $email->forceFill(['delivery_attempts' => $attempts, 'last_error' => $error, 'status' => $failed ? InboundEmail::FAILED : InboundEmail::PENDING,
            'next_attempt_at' => $failed ? null : now()->addMinutes($retryIn)])->save();
    }
}
