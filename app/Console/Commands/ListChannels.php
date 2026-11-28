<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnection;
use Illuminate\Console\Command;

/** Lists businesses' channel connections. Tokens are never shown, only their state. */
class ListChannels extends Command
{
    protected $signature = 'connect:channels';

    protected $description = 'List channel connections and token status';

    public function handle(): int
    {
        $rows = ChannelConnection::query()->with(['business', 'activeAccessToken'])->orderBy('business_id')->get()
            ->map(function (ChannelConnection $connection): array {
                $token = $connection->activeAccessToken;

                return [
                    $connection->business->slug, $connection->provider, $connection->external_id, $connection->account_id,
                    $connection->display_phone ?? '', $connection->is_active && $connection->business->is_active ? 'active' : 'inactive', $connection->response_mode,
                    $token === null ? 'missing' : ($token->isExpired() ? 'EXPIRED' : 'ok '.$token->hint().($token->expires_at ? ' until '.$token->expires_at->toDateString() : '')),
                ];
            });
        $this->table(['Business', 'Provider', 'Phone number ID', 'WABA ID', 'Display', 'Status', 'Replies', 'Token'], $rows);

        return self::SUCCESS;
    }
}
