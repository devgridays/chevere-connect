<?php

namespace App\Console\Commands;

use App\Api\ApiClient;
use App\Audit\AuditLog;
use Illuminate\Console\Command;

/** Lists API clients (never tokens) or revokes one. */
class ApiClients extends Command
{
    protected $signature = 'connect:api-clients {--revoke= : Revoke this client ID}';

    protected $description = 'List API clients, or revoke one';

    public function handle(): int
    {
        if ($id = $this->option('revoke')) {
            $client = ApiClient::query()->whereNull('revoked_at')->find(strtolower((string) $id));
            if ($client === null) {
                $this->error('No active client with that ID.');

                return self::FAILURE;
            }
            $client->forceFill(['revoked_at' => now()])->save();
            AuditLog::record('cli', 'api_client.revoked', $client->business_id, ['api_client_id' => $client->id, 'name' => $client->name]);
            $this->info("Revoked {$client->name}. Its token stops working immediately.");

            return self::SUCCESS;
        }

        $this->table(['ID', 'Name', 'Token starts', 'Scopes', 'Business', 'Last used', 'State'], ApiClient::query()->with('business')->orderBy('created_at')->get()
            ->map(fn (ApiClient $c) => [$c->id, $c->name, $c->token_prefix.'…', implode(', ', $c->scopes), $c->business?->slug ?? 'all',
                $c->last_used_at?->diffForHumans() ?? 'never', $c->revoked_at ? 'revoked' : 'active']));

        return self::SUCCESS;
    }
}
