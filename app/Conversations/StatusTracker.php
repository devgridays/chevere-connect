<?php

namespace App\Conversations;

use App\Channels\ChannelConnection;
use Illuminate\Support\Facades\DB;

/**
 * Applies provider delivery notifications to our outbound messages.
 * Order: accepted < sent < delivered < read. A status only moves forward
 * (a late "delivered" never overwrites "read"); "failed" applies only before
 * delivery. Each update is one conditional UPDATE, so it is safe under replays
 * and concurrency. Unknown message IDs are ignored.
 */
class StatusTracker
{
    /** Which current statuses each incoming status may replace. */
    private const FROM = [
        'sent' => ['accepted'],
        'delivered' => ['accepted', 'sent'],
        'read' => ['accepted', 'sent', 'delivered'],
        'failed' => ['accepted', 'sent'],
    ];

    /** @return bool whether a message changed */
    public function apply(ChannelConnection $connection, StatusUpdate $update): bool
    {
        if ($update->connectionExternalId !== $connection->external_id) {
            return false;
        }
        $changes = match ($update->status) {
            'sent' => ['status' => Message::SENT],
            'delivered' => ['status' => Message::DELIVERED, 'delivered_at' => $update->at],
            'read' => ['status' => Message::READ, 'read_at' => $update->at, 'delivered_at' => DB::raw('COALESCE(delivered_at, '.DB::getPdo()->quote($update->at->toIso8601String()).'::timestamptz)')],
            'failed' => ['status' => Message::FAILED, 'error_code' => $update->errorCode ?? 'provider_failed', 'error_detail' => $update->errorDetail ?? 'Reported as failed by the provider.'],
        };

        return DB::table('messages')
            ->where('business_id', $connection->business_id)
            ->where('provider', $update->provider)
            ->where('provider_message_id', $update->providerMessageId)
            ->where('direction', Message::OUTBOUND)
            ->whereIn('status', self::FROM[$update->status])
            ->update($changes + ['updated_at' => now()]) > 0;
    }
}
