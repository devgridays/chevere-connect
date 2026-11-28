<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnection;
use App\Channels\ChannelRegistry;
use App\Tenancy\Business;
use Illuminate\Console\Command;

/** Chooses how a business number answers: manual (nothing automatic) or static (welcome message). */
class SetResponseMode extends Command
{
    protected $signature = 'connect:set-response
        {--business= : Business slug, e.g. chevere-ia}
        {--mode= : manual or static}
        {--welcome= : Welcome text for static mode (keeps the current one if omitted)}
        {--phone-number-id= : Which number, if the business has several}';

    protected $description = 'Set a number\'s automatic reply mode and welcome text';

    public function handle(ChannelRegistry $registry): int
    {
        $mode = (string) $this->option('mode');
        if (! in_array($mode, [ChannelConnection::MODE_MANUAL, ChannelConnection::MODE_STATIC], true)) {
            $this->error('Use --mode=manual or --mode=static.');

            return self::FAILURE;
        }
        $business = Business::query()->where('slug', (string) $this->option('business'))->first();
        $connections = $business?->channelConnections()->when($this->option('phone-number-id'), fn ($q, $id) => $q->where('external_id', $id))->get() ?? collect();
        if ($connections->count() !== 1) {
            $this->error($business === null ? 'Unknown business.' : ($connections->isEmpty() ? 'No matching number.' : 'Several numbers: add --phone-number-id.'));

            return self::FAILURE;
        }
        $connection = $connections->first();

        $welcome = $this->option('welcome') !== null ? trim((string) $this->option('welcome')) : $connection->welcome_message;
        if ($mode === ChannelConnection::MODE_STATIC && ($welcome === null || $welcome === '' || mb_strlen($welcome) > 4096)) {
            $this->error('Static mode needs a welcome text (--welcome="…", up to 4096 characters).');

            return self::FAILURE;
        }

        $registry->upsertWhatsApp('cli', $business, ['phone_number_id' => $connection->external_id, 'waba_id' => $connection->account_id,
            'response_mode' => $mode, 'welcome_message' => $welcome === '' ? null : $welcome]);
        $this->info("{$business->slug} number {$connection->external_id}: {$mode} replies".($mode === ChannelConnection::MODE_STATIC ? '. Welcome: "'.mb_strimwidth($welcome, 0, 70, '…').'"' : ' (nothing is sent automatically).'));

        return self::SUCCESS;
    }
}
