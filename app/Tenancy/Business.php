<?php

namespace App\Tenancy;

use App\Channels\ChannelConnection;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Connect tenant (customer), e.g. Chévere IA (slug chevere-ia). The slug may
 * match a Chévere IA dashboard workspace ID; the apps never share tables.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property bool $is_active
 * @property string $timezone
 * @property array<string, list<array{0: string, 1: string}>>|null $business_hours null: always open
 * @property string|null $after_hours_message
 */
class Business extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'business_hours' => 'array'];
    }

    /** Inside business hours right now (or at $moment)? No hours set means always open. */
    public function isOpen(?CarbonInterface $moment = null): bool
    {
        return BusinessHours::isOpen($this->business_hours, $this->timezone ?: 'America/Santo_Domingo', $moment ?? now());
    }

    public function channelConnections(): HasMany
    {
        return $this->hasMany(ChannelConnection::class);
    }
}
