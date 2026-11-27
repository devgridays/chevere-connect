<?php

namespace App\Channels;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A secret for a channel connection (today: the Meta access token).
 * Encrypted at rest, hidden from arrays/JSON, never logged. Rotation revokes
 * the previous active credential; at most one active per connection and kind.
 *
 * @property string $id
 * @property string $kind
 * @property string $secret
 */
class ChannelCredential extends Model
{
    use HasUlids;

    public const ACCESS_TOKEN = 'access_token';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'expires_at' => 'datetime', 'revoked_at' => 'datetime'];
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class, 'channel_connection_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /** Last four characters only, for "is this the right token?" checks. */
    public function hint(): string
    {
        return '…'.substr($this->secret, -4);
    }
}
