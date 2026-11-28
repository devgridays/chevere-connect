<?php

namespace App\Console\Commands;

use App\Api\ApiClient;
use App\Audit\AuditLog;
use App\Tenancy\Business;
use Illuminate\Console\Command;

/** Creates an API client and prints its token ONCE (only a hash is stored). */
class CreateApiClient extends Command
{
    protected $signature = 'connect:create-api-client
        {name : Who uses it, e.g. "Chévere IA dashboard"}
        {--scope=* : Allowed scopes (repeat), or --all-scopes}
        {--all-scopes : Every scope}
        {--business= : Limit the client to one business slug (default: all businesses)}';

    protected $description = 'Create an API client and show its token once';

    public function handle(): int
    {
        $scopes = $this->option('all-scopes') ? array_keys(ApiClient::SCOPES) : array_values(array_unique($this->option('scope')));
        $unknown = array_diff($scopes, array_keys(ApiClient::SCOPES));
        if ($scopes === [] || $unknown !== []) {
            $this->error($scopes === [] ? 'Give --scope (repeatable) or --all-scopes.' : 'Unknown scope(s): '.implode(', ', $unknown));
            $this->line('Scopes: '.implode(', ', array_keys(ApiClient::SCOPES)));

            return self::FAILURE;
        }
        $business = null;
        if ($this->option('business')) {
            $business = Business::query()->firstWhere('slug', $this->option('business'));
            if ($business === null) {
                $this->error('Unknown business.');

                return self::FAILURE;
            }
        }

        [$client, $token] = ApiClient::issue((string) $this->argument('name'), $scopes, $business);
        AuditLog::record('cli', 'api_client.created', $business?->id, ['api_client_id' => $client->id, 'name' => $client->name, 'scopes' => $scopes]);

        $this->info("API client created: {$client->name} ({$client->id})");
        $this->line('Scopes: '.implode(', ', $scopes).($business ? " | only business {$business->slug}" : ' | all businesses'));
        $this->newLine();
        $this->warn('Token (shown only now; store it in the caller\'s .env, never in Git):');
        $this->line($token);

        return self::SUCCESS;
    }
}
