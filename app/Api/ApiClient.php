<?php

namespace App\Api;

use App\Tenancy\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A caller of the versioned API. The plain token is shown once at creation;
 * only its SHA-256 hash is stored.
 *
 * @property string $id
 * @property string $name
 * @property list<string> $scopes
 * @property string|null $business_id
 */
class ApiClient extends Model
{
    use HasUlids;

    /** Everything a client can be allowed to do. */
    public const SCOPES = [
        'businesses:read' => 'Read businesses and their channel status',
        'businesses:write' => 'Create and update businesses',
        'channels:write' => 'Register and update numbers, tokens and reply settings',
        'conversations:read' => 'Read conversations and messages',
        'messages:send' => 'Send manual replies',
        'ops:read' => 'Read operational status (queues, failures)',
    ];

    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['scopes' => 'array', 'last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** @return array{0: self, 1: string} the client and its plain token (show once) */
    public static function issue(string $name, array $scopes, ?Business $business = null): array
    {
        $token = 'cc_'.Str::random(48);
        $client = self::create(['name' => $name, 'scopes' => array_values($scopes), 'business_id' => $business?->id,
            'token_prefix' => substr($token, 0, 12), 'token_hash' => hash('sha256', $token)]);

        return [$client, $token];
    }

    public static function findByToken(string $token): ?self
    {
        return self::query()->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }

    /** Platform clients (no business) may act on any business; others only on theirs. */
    public function mayAccess(Business $business): bool
    {
        return $this->business_id === null || $this->business_id === $business->id;
    }
}
