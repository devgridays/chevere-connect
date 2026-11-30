<?php

namespace App\Channels\Email;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One email received at a forwarding address. `content` (encrypted) holds the
 * normalized email until Agents accepts it; then only these details remain.
 *
 * @property string $id
 * @property ?string $business_id
 * @property ?string $address_id
 * @property string $status
 * @property array<string, mixed>|null $content
 * @property int $delivery_attempts
 */
class InboundEmail extends Model
{
    use HasUlids;

    public const PENDING = 'pending_delivery';

    public const WAITING = 'waiting_for_agents';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    public const EXPIRED = 'expired';

    public const REJECTED = 'rejected_unknown_address';

    public const GMAIL_CONFIRMATION = 'gmail_confirmation';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['content' => 'encrypted:array', 'next_attempt_at' => 'datetime', 'received_at' => 'datetime',
            'delivered_at' => 'datetime', 'content_cleared_at' => 'datetime'];
    }
}
