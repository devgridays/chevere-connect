<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Inbound email (chevere-agents Step 6): one private address per business, and
 * one row per received email. The email content is kept encrypted only until
 * Chévere IA Agents accepts it, 7 days at most (decision D16).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_provider_known');
        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_provider_known CHECK (provider IN ('whatsapp', 'resend_inbound'))");

        Schema::create('inbound_email_addresses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained('businesses')->restrictOnDelete();
            $table->string('address', 254)->unique();
            $table->boolean('is_active')->default(true);
            $table->text('gmail_confirmation')->nullable(); // encrypted JSON: code and link while Gmail forwarding is not confirmed
            $table->timestampTz('gmail_confirmation_at')->nullable();
            $table->timestampTz('last_email_at')->nullable();
            $table->timestampTz('rotated_at')->nullable();
            $table->timestampsTz();
            $table->index(['business_id', 'is_active']);
        });
        DB::statement("ALTER TABLE inbound_email_addresses ADD CONSTRAINT inbound_address_lowercase CHECK (address = lower(address) AND address LIKE '%@%')");
        // One active address per business.
        DB::statement('CREATE UNIQUE INDEX inbound_one_active_address ON inbound_email_addresses (business_id) WHERE is_active');

        Schema::create('inbound_emails', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->nullable()->constrained('businesses')->restrictOnDelete();
            $table->foreignUlid('address_id')->nullable()->constrained('inbound_email_addresses')->restrictOnDelete();
            $table->ulid('webhook_event_id')->nullable();
            $table->string('provider_email_id', 100)->unique();
            $table->string('message_id', 500)->nullable();
            $table->string('status', 32);
            $table->string('sender_domain', 253)->nullable();
            $table->unsignedInteger('text_length')->default(0);
            $table->unsignedSmallInteger('attachments')->default(0);
            $table->text('content')->nullable(); // encrypted normalized email, removed once Agents accepts it
            $table->unsignedSmallInteger('delivery_attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('content_cleared_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'next_attempt_at']);
            $table->index(['business_id', 'received_at']);
        });
        DB::statement("ALTER TABLE inbound_emails ADD CONSTRAINT inbound_email_status CHECK (status IN ('rejected_unknown_address', 'duplicate', 'gmail_confirmation', 'pending_delivery', 'waiting_for_agents', 'delivered', 'failed', 'expired'))");
        DB::statement('CREATE UNIQUE INDEX inbound_emails_business_message ON inbound_emails (business_id, message_id) WHERE message_id IS NOT NULL AND business_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_emails');
        Schema::dropIfExists('inbound_email_addresses');
        DB::table('webhook_events')->where('provider', 'resend_inbound')->delete();
        DB::statement('ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_provider_known');
        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_provider_known CHECK (provider IN ('whatsapp'))");
    }
};
