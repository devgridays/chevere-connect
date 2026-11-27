<?php

namespace App\Tenancy;

use App\Channels\ChannelConnection;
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
 */
class Business extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function channelConnections(): HasMany
    {
        return $this->hasMany(ChannelConnection::class);
    }
}
