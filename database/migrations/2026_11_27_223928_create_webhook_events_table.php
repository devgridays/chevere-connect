<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Durable inbox for provider webhooks (WhatsApp first). An event is stored
 * here, encrypted, before the provider gets its 200; a queued job processes
 * it afterwards. payload_sha256 makes repeated deliveries of the same body
 * land on one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('provider', 32);
            $table->char('payload_sha256', 64);
            $table->text('payload'); // encrypted JSON (contains phone numbers and message text)
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestampTz('received_at');
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('processing_started_at')->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'payload_sha256']);
            $table->index(['status', 'dispatched_at']);
            $table->index(['status', 'received_at']);
        });

        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_status_known CHECK (status IN ('pending', 'processing', 'processed', 'failed'))");
        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_provider_known CHECK (provider IN ('whatsapp'))");
        DB::statement("ALTER TABLE webhook_events ADD CONSTRAINT webhook_events_sha256_format CHECK (payload_sha256 ~ '^[0-9a-f]{64}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
