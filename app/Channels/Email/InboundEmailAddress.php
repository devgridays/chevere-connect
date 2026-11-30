<?php

namespace App\Channels\Email;

use App\Tenancy\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A business's private forwarding address, e.g. safe-clean-rd-k7f3q9@in.chevereia.com.
 *
 * @property string $id
 * @property string $business_id
 * @property string $address
 * @property bool $is_active
 * @property array{code: ?string, link: ?string}|null $gmail_confirmation
 */
class InboundEmailAddress extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'gmail_confirmation' => 'encrypted:array', 'gmail_confirmation_at' => 'datetime',
            'last_email_at' => 'datetime', 'rotated_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
