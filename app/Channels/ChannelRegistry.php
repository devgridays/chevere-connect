<?php

namespace App\Channels;

use App\Api\ApiClient;
use App\Audit\AuditLog;
use App\Tenancy\Business;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The one place that creates businesses, registers WhatsApp numbers, rotates
 * tokens and changes reply settings. Used by the command line and the API, so
 * both follow the same rules and leave the same audit trail.
 */
class ChannelRegistry
{
    /** @param array{name?: string, is_active?: bool} $attributes */
    public function upsertBusiness(ApiClient|string $actor, string $slug, array $attributes): Business
    {
        return DB::transaction(function () use ($actor, $slug, $attributes): Business {
            $business = Business::query()->lockForUpdate()->firstWhere('slug', $slug);
            $creating = $business === null;
            if ($creating && blank($attributes['name'] ?? null)) {
                throw new ChannelRegistryException('name_required', 'A new business needs a name.');
            }
            $business ??= new Business(['slug' => $slug, 'is_active' => true]);
            $business->fill(array_intersect_key($attributes, array_flip(['name', 'is_active', 'timezone', 'business_hours', 'after_hours_message'])));
            $changed = array_keys($business->getDirty());
            $business->save();
            $business->refresh();
            if ($creating || $changed !== []) {
                AuditLog::record($actor, $creating ? 'business.created' : 'business.updated', $business->id, ['slug' => $slug, 'fields' => array_values(array_diff($changed, ['slug']))]);
            }

            return $business;
        });
    }

    /**
     * Register or update a WhatsApp number for a business. A token, when
     * given, replaces the active one (rotation). Never logs the token.
     *
     * @param  array{phone_number_id: string, waba_id: string, display_phone?: ?string, label?: ?string, is_active?: bool, response_mode?: string, welcome_message?: ?string}  $data
     */
    public function upsertWhatsApp(ApiClient|string $actor, Business $business, array $data, ?string $token = null, ?CarbonInterface $tokenExpiresAt = null): ChannelConnection
    {
        return DB::transaction(function () use ($actor, $business, $data, $token, $tokenExpiresAt): ChannelConnection {
            $connection = ChannelConnection::query()->lockForUpdate()
                ->where('provider', ChannelConnection::WHATSAPP)->where('external_id', $data['phone_number_id'])->first();
            if ($connection !== null && $connection->business_id !== $business->id) {
                throw new ChannelRegistryException('number_taken', 'This phone number ID already belongs to another business.');
            }
            $creating = $connection === null;
            $connection ??= new ChannelConnection(['provider' => ChannelConnection::WHATSAPP, 'external_id' => $data['phone_number_id'], 'business_id' => $business->id]);
            // Only the fields that were given change; new numbers get sensible defaults.
            $attributes = ['account_id' => $data['waba_id']];
            foreach (['display_phone', 'label', 'is_active', 'response_mode'] as $field) {
                if (array_key_exists($field, $data) && $data[$field] !== null) {
                    $attributes[$field] = $data[$field];
                }
            }
            if (array_key_exists('welcome_message', $data)) {
                $attributes['welcome_message'] = filled($data['welcome_message']) ? trim((string) $data['welcome_message']) : null;
            }
            if ($creating) {
                $attributes += ['label' => 'WhatsApp', 'is_active' => true, 'response_mode' => ChannelConnection::MODE_MANUAL];
            }
            $connection->fill($attributes);
            if ($connection->response_mode === ChannelConnection::MODE_STATIC && blank($connection->welcome_message)) {
                throw new ChannelRegistryException('welcome_required', 'Static replies need a welcome message.');
            }
            $changed = array_values(array_diff(array_keys($connection->getDirty()), ['provider', 'external_id', 'business_id']));
            $connection->save();

            if ($creating || $changed !== []) {
                AuditLog::record($actor, $creating ? 'channel.created' : 'channel.updated', $business->id, ['phone_number_id' => $connection->external_id, 'fields' => $changed]);
            }
            if ($token !== null) {
                $connection->credentials()->where('kind', ChannelCredential::ACCESS_TOKEN)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $connection->credentials()->create(['kind' => ChannelCredential::ACCESS_TOKEN, 'secret' => $token, 'expires_at' => $tokenExpiresAt]);
                AuditLog::record($actor, 'channel.token_rotated', $business->id, ['phone_number_id' => $connection->external_id,
                    'token_hint' => '…'.substr($token, -4), 'expires_at' => $tokenExpiresAt?->toIso8601String()]);
            }

            return $connection->refresh();
        });
    }
}
