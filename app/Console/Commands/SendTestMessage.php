<?php

namespace App\Console\Commands;

use App\Channels\ChannelConnection;
use App\Conversations\Message;
use App\Conversations\MessageStore;
use App\Conversations\OutboundMessages;
use App\Conversations\OutsideServiceWindow;
use App\Tenancy\Business;
use Illuminate\Console\Command;

/**
 * Sends ONE real WhatsApp text, for manual checks (Step 6 gate). Always asks
 * for confirmation in an interactive terminal; refuses otherwise.
 */
class SendTestMessage extends Command
{
    protected $signature = 'connect:send-test-message
        {--business= : Business slug, e.g. chevere-ia}
        {--to= : Recipient WhatsApp number with country code, digits only, e.g. 18095551234}
        {--text= : The text to send}
        {--phone-number-id= : Which of the business numbers to send from (if it has several)}
        {--skip-window-check : Send even if Connect has not seen a message from this person in 24 hours (Meta still enforces the window)}';

    protected $description = 'Send one REAL WhatsApp text from a business number (asks for confirmation)';

    public function handle(MessageStore $store, OutboundMessages $outbound): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('This sends a real message: run it in an interactive terminal so it can ask for confirmation.');

            return self::FAILURE;
        }
        $to = preg_replace('/\D+/', '', (string) $this->option('to'));
        $text = trim((string) $this->option('text'));
        if (! preg_match('/\A[1-9][0-9]{7,14}\z/', $to) || $text === '') {
            $this->error('Give --to (country code and number, digits only) and --text.');

            return self::FAILURE;
        }

        $business = Business::query()->where('slug', (string) $this->option('business'))->first();
        if ($business === null) {
            $this->error('Unknown business. See php artisan connect:channels.');

            return self::FAILURE;
        }
        $connections = $business->channelConnections()->where('provider', ChannelConnection::WHATSAPP)->where('is_active', true)
            ->when($this->option('phone-number-id'), fn ($q, $id) => $q->where('external_id', $id))->get();
        if ($connections->count() !== 1) {
            $this->error($connections->isEmpty() ? 'This business has no active WhatsApp number.' : 'This business has several numbers: add --phone-number-id.');

            return self::FAILURE;
        }
        $connection = $connections->first();

        $conversation = $store->conversationWith($connection, $to);
        $open = $outbound->withinWindow($conversation);
        $this->table(['From (phone number ID)', 'To', 'Text', '24-hour window'], [[
            $connection->external_id.($connection->display_phone ? " (+{$connection->display_phone})" : ''), '+'.$to,
            mb_strimwidth($text, 0, 60, '…'),
            $open ? 'open (last message '.$conversation->last_inbound_at->diffForHumans().')' : 'not seen by Connect',
        ]]);
        if (! $open && ! $this->option('skip-window-check')) {
            $this->error('Connect has not received a message from this person in the last 24 hours, so free text is not allowed.');
            $this->line('If you wrote to the business number from this phone in the last 24 hours (Connect cannot see it until webhooks reach it), add --skip-window-check: Meta will accept it, or refuse it and nothing is delivered.');

            return self::FAILURE;
        }
        if (! $this->confirm('This sends a REAL WhatsApp message to +'.$to.'. Continue?', false)) {
            $this->line('Cancelled. Nothing was sent.');

            return self::SUCCESS;
        }

        try {
            $message = $outbound->queueText($conversation, $text, skipWindowCheck: (bool) $this->option('skip-window-check'));
        } catch (OutsideServiceWindow $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $message = $outbound->deliver($message, skipWindowCheck: (bool) $this->option('skip-window-check'));

        match ($message->status) {
            Message::ACCEPTED => $this->info("Accepted by WhatsApp. Message ID: {$message->provider_message_id}"),
            Message::UNCERTAIN => $this->warn("Uncertain ({$message->error_code}): {$message->error_detail} Check the phone before sending again."),
            default => $this->error("Not sent ({$message->error_code}): {$message->error_detail}"),
        };

        return $message->status === Message::ACCEPTED ? self::SUCCESS : self::FAILURE;
    }
}
