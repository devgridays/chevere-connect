<?php

namespace App\Webhooks;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * One provider webhook delivery in the durable inbox.
 *
 * The payload is encrypted at rest with the app key. Never log it; refer to
 * events by id only.
 *
 * @property string $id
 * @property string $provider
 * @property string $payload_sha256
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int $attempts
 */
class WebhookEvent extends Model
{
    use HasUlids, MassPrunable;

    public const PENDING = 'pending';

    public const PROCESSING = 'processing';

    public const PROCESSED = 'processed';

    public const FAILED = 'failed';

    protected $guarded = [];

    protected $hidden = ['payload'];

    protected function casts(): array
    {
        return [
            'payload' => 'encrypted:array',
            'attempts' => 'integer',
            'received_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'processing_started_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /** Retention: processed events after N days, failed ones after M days (config/webhooks.php). */
    public function prunable(): Builder
    {
        return static::query()->where(fn (Builder $query) => $query
            ->where(fn (Builder $q) => $q->where('status', self::PROCESSED)->where('processed_at', '<', now()->subDays((int) config('webhooks.retention.processed_days'))))
            ->orWhere(fn (Builder $q) => $q->where('status', self::FAILED)->where('updated_at', '<', now()->subDays((int) config('webhooks.retention.failed_days')))));
    }
}
