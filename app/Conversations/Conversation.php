<?php

namespace App\Conversations;

use App\Channels\ChannelConnection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The thread between one contact and one business number. last_inbound_at
 * drives WhatsApp's 24-hour service window (Step 6).
 */
class Conversation extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_inbound_at' => 'datetime', 'last_message_at' => 'datetime'];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function channelConnection(): BelongsTo
    {
        return $this->belongsTo(ChannelConnection::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
