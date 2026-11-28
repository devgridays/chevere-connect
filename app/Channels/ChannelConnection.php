<?php

namespace App\Channels;

use App\Tenancy\Business;
use App\Webhooks\WebhookEvent;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One provider number belonging to a business. For WhatsApp: external_id is
 * the phone number ID and account_id the WABA ID it must belong to.
 *
 * @property string $id
 * @property string $business_id
 * @property string $provider
 * @property string $external_id
 * @property string $account_id
 * @property bool $is_active
 */
class ChannelConnection extends Model
{
    use HasUlids;

    public const WHATSAPP = 'whatsapp';

    public const MODE_MANUAL = 'manual';

    public const MODE_STATIC = 'static';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function credentials(): HasMany
    {
        return $this->hasMany(ChannelCredential::class);
    }

    public function activeAccessToken(): HasOne
    {
        return $this->hasOne(ChannelCredential::class)->where('kind', ChannelCredential::ACCESS_TOKEN)->whereNull('revoked_at');
    }

    public function webhookEvents(): BelongsToMany
    {
        return $this->belongsToMany(WebhookEvent::class, 'webhook_event_connections');
    }
}
