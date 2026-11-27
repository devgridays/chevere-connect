<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnection;
use App\Channels\ChannelCredential;
use App\Tenancy\Business;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Registers (or updates) a business and its WhatsApp number. The access token
 * is typed at a hidden prompt, encrypted, and never printed or logged.
 * Running it again with a new token rotates it (the old one is revoked).
 */
class SetupWhatsAppChannel extends Command
{
    protected $signature = 'connect:setup-whatsapp-channel
        {--business= : Business slug, e.g. chevere-ia}
        {--business-name= : Display name, e.g. "Chévere IA" (needed when creating the business)}
        {--phone-number-id= : Meta phone number ID}
        {--waba-id= : Meta WhatsApp Business Account ID}
        {--display-phone= : The number people see, e.g. 15551727822}
        {--label= : Short description, e.g. "Sandbox"}
        {--token-expires= : Token expiry date (YYYY-MM-DD), if it has one}
        {--without-token : Register or update without asking for a token}
        {--inactive : Register the number as inactive}';

    protected $description = 'Register a business WhatsApp number and its access token (prompted privately)';

    public function handle(): int
    {
        $input = [
            'business' => $this->option('business'), 'business_name' => $this->option('business-name'),
            'phone_number_id' => $this->option('phone-number-id'), 'waba_id' => $this->option('waba-id'),
            'display_phone' => $this->option('display-phone'), 'label' => $this->option('label') ?: 'WhatsApp',
            'token_expires' => $this->option('token-expires'),
        ];
        $validator = Validator::make($input, [
            'business' => ['required', 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'business_name' => ['nullable', 'string', 'max:120'],
            'phone_number_id' => ['required', 'string', 'regex:/\A[0-9]{5,64}\z/'],
            'waba_id' => ['required', 'string', 'regex:/\A[0-9]{5,64}\z/'],
            'display_phone' => ['nullable', 'string', 'regex:/\A[0-9]{7,15}\z/'],
            'label' => ['required', 'string', 'max:120'],
            'token_expires' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $business = Business::query()->where('slug', $input['business'])->first();
        if ($business === null && blank($input['business_name'])) {
            $this->error('New business: add --business-name.');

            return self::FAILURE;
        }
        $existing = ChannelConnection::query()->where('provider', ChannelConnection::WHATSAPP)->where('external_id', $input['phone_number_id'])->first();
        if ($existing !== null && ($business === null || $existing->business_id !== $business->id)) {
            $this->error('This phone number ID already belongs to another business. Nothing was changed.');

            return self::FAILURE;
        }

        $token = null;
        if (! $this->option('without-token')) {
            if (! $this->input->isInteractive()) {
                $this->error('Run interactively to type the token privately, or pass --without-token.');

                return self::FAILURE;
            }
            $token = trim((string) $this->secret('Meta access token (hidden)'));
            if (strlen($token) < 20) {
                $this->error('That does not look like an access token. Nothing was changed.');

                return self::FAILURE;
            }
        }

        $connection = DB::transaction(function () use ($business, $input, $existing, $token): ChannelConnection {
            $business ??= Business::create(['slug' => $input['business'], 'name' => $input['business_name']]);
            if ($input['business_name'] && $business->name !== $input['business_name']) {
                $business->update(['name' => $input['business_name']]);
            }
            $connection = $existing ?? new ChannelConnection(['provider' => ChannelConnection::WHATSAPP, 'external_id' => $input['phone_number_id']]);
            $connection->fill(['business_id' => $business->id, 'account_id' => $input['waba_id'], 'display_phone' => $input['display_phone'],
                'label' => $input['label'], 'is_active' => ! $this->option('inactive')])->save();

            if ($token !== null) {
                $connection->credentials()->where('kind', ChannelCredential::ACCESS_TOKEN)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $connection->credentials()->create(['kind' => ChannelCredential::ACCESS_TOKEN, 'secret' => $token,
                    'expires_at' => $input['token_expires'] ? Carbon::parse($input['token_expires'])->endOfDay() : null]);
            }

            return $connection;
        });

        $this->info(($existing ? 'Updated' : 'Registered')." WhatsApp number {$connection->external_id} for {$input['business']}".($connection->is_active ? '' : ' (inactive)').'.');
        if ($token !== null) {
            $this->line('Access token stored encrypted (ends with '.substr($token, -4).').');
        }

        return self::SUCCESS;
    }
}
