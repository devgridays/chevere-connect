<?php

namespace App\Audit;

use App\Api\ApiClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records who changed what. Details are a small object of non-secret values
 * (never tokens, message text or payloads).
 */
final class AuditLog
{
    /** @param array<string, mixed> $details */
    public static function record(ApiClient|string $actor, string $action, ?string $businessId, array $details = []): void
    {
        DB::table('audit_logs')->insert([
            'id' => strtolower((string) Str::ulid()),
            'actor_type' => $actor instanceof ApiClient ? 'api_client' : 'cli',
            'actor_id' => $actor instanceof ApiClient ? $actor->id : null,
            'actor_name' => $actor instanceof ApiClient ? $actor->name : mb_substr($actor, 0, 120),
            'business_id' => $businessId,
            'action' => $action,
            'details' => json_encode((object) $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);
    }
}
