<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tenants and their channels:
 *  - businesses: Connect's tenants (customers), e.g. chevere-ia;
 *  - channel_connections: one per provider number (WhatsApp phone number ID),
 *    unique across all tenants, with the WABA it must belong to;
 *  - channel_credentials: encrypted access tokens with expiry and rotation;
 *    only one active credential of each kind per connection;
 *  - webhook_event_connections: which connection(s) each inbox event is for.
 * Webhook events whose number is unknown or inactive are "quarantined".
 * External provider IDs are strings, never integers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('slug', 64)->unique();
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });

        Schema::create('channel_connections', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->restrictOnDelete();
            $table->string('provider', 32);
            $table->string('external_id', 64);     // WhatsApp: phone number ID
            $table->string('account_id', 64);      // WhatsApp: WABA ID
            $table->string('display_phone', 32)->nullable();
            $table->string('label', 120);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['provider', 'external_id']);
            $table->index('business_id');
        });

        Schema::create('channel_credentials', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('channel_connection_id')->constrained()->restrictOnDelete();
            $table->string('kind', 32);
            $table->text('secret'); // encrypted with the app key
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['channel_connection_id', 'kind']);
        });

        Schema::create('webhook_event_connections', function (Blueprint $table): void {
            $table->foreignUlid('webhook_event_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('channel_connection_id')->constrained()->restrictOnDelete();
            $table->primary(['webhook_event_id', 'channel_connection_id']);
            $table->index('channel_connection_id');
        });

        Schema::table('webhook_events', function (Blueprint $table): void {
            $table->string('quarantine_reason', 255)->nullable()->after('last_error');
        });

        foreach ([
            "ALTER TABLE businesses ADD CONSTRAINT businesses_slug_format CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$')",
            'ALTER TABLE businesses ADD CONSTRAINT businesses_name_nonblank CHECK (length(btrim(name)) > 0)',
            "ALTER TABLE channel_connections ADD CONSTRAINT connections_provider_known CHECK (provider IN ('whatsapp'))",
            "ALTER TABLE channel_connections ADD CONSTRAINT connections_external_id_digits CHECK (external_id ~ '^[0-9]{5,64}$')",
            "ALTER TABLE channel_connections ADD CONSTRAINT connections_account_id_digits CHECK (account_id ~ '^[0-9]{5,64}$')",
            "ALTER TABLE channel_credentials ADD CONSTRAINT credentials_kind_known CHECK (kind IN ('access_token'))",
            'CREATE UNIQUE INDEX channel_credentials_one_active ON channel_credentials (channel_connection_id, kind) WHERE revoked_at IS NULL',
            'ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_status_known',
            "ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_status_known CHECK (status IN ('pending', 'processing', 'processed', 'failed', 'quarantined'))",
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        DB::table('webhook_events')->where('status', 'quarantined')->update(['status' => 'failed']);
        DB::statement('ALTER TABLE webhook_events DROP CONSTRAINT webhook_events_status_known');
        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_status_known CHECK (status IN ('pending', 'processing', 'processed', 'failed'))");
        Schema::table('webhook_events', fn (Blueprint $table) => $table->dropColumn('quarantine_reason'));
        Schema::dropIfExists('webhook_event_connections');
        Schema::dropIfExists('channel_credentials');
        Schema::dropIfExists('channel_connections');
        Schema::dropIfExists('businesses');
    }
};
