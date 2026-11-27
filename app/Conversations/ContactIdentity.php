<?php

namespace App\Conversations;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** How a contact is known on a channel (WhatsApp: wa_id), unique per business. */
class ContactIdentity extends Model
{
    use HasUlids;

    protected $guarded = [];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }
}
