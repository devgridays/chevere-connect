<?php

namespace App\Console\Commands;

use App\Channels\Email\InboundEmail;
use Illuminate\Console\Command;

/** php artisan connect:retry-inbound-emails {id?} --failed: send failed forwarded emails again (only while their text is still kept). */
class RetryInboundEmails extends Command
{
    protected $signature = 'connect:retry-inbound-emails {id? : One inbound email id} {--failed : All failed emails}';

    protected $description = 'Send failed forwarded emails to Agents again';

    public function handle(): int
    {
        $query = InboundEmail::query()->where('status', InboundEmail::FAILED)->whereNotNull('content');
        if ($this->argument('id')) {
            $query->whereKey($this->argument('id'));
        } elseif (! $this->option('failed')) {
            $this->error('Give an id or --failed.');

            return self::FAILURE;
        }
        $count = $query->update(['status' => InboundEmail::PENDING, 'delivery_attempts' => 0, 'next_attempt_at' => now(), 'last_error' => null]);
        $this->info("{$count} email(s) will be sent again within a minute.");

        return self::SUCCESS;
    }
}
