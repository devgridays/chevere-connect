<?php

namespace App\Conversations;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in a conversation. body and content are encrypted at rest.
 *
 * @property string $body
 * @property array<string, mixed> $content
 */
class Message extends Model
{
    use HasUlids;

    public const INBOUND = 'inbound';

    public const OUTBOUND = 'outbound';

    public const RECEIVED = 'received';

    public const PENDING = 'pending';

    public const SENDING = 'sending';

    public const ACCEPTED = 'accepted';

    public const FAILED = 'failed';

    public const UNCERTAIN = 'uncertain';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const READ = 'read';

    public const ORIGIN_MANUAL = 'manual';

    public const ORIGIN_AUTO_WELCOME = 'auto_welcome';

    public const ORIGIN_AUTO_AFTER_HOURS = 'auto_after_hours';

    protected $guarded = [];

    protected $hidden = ['body', 'content'];

    protected function casts(): array
    {
        return ['body' => 'encrypted', 'content' => 'encrypted:array', 'sent_at' => 'datetime', 'send_started_at' => 'datetime', 'accepted_at' => 'datetime', 'delivered_at' => 'datetime', 'read_at' => 'datetime'];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
