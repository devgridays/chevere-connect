<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Outbound delivery on messages. An outgoing message is stored ("pending")
 * before any provider call, so its intent survives crashes; the provider
 * message ID only exists once the provider accepted it.
 *
 * status: inbound rows are "received"; outbound rows move
 *   pending → sending → accepted | failed | uncertain
 * ("uncertain": timeout or provider 5xx, we cannot know if it went out;
 * never retried automatically). Step 7 adds sent/delivered/read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table): void {
            $table->string('status', 16)->default('received')->after('type');
            $table->string('idempotency_key', 128)->nullable()->after('provider_message_id');
            $table->string('error_code', 32)->nullable();
            $table->string('error_detail', 255)->nullable();
            $table->timestampTz('send_started_at')->nullable();
            $table->timestampTz('accepted_at')->nullable();
            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['status', 'direction']);
        });

        foreach ([
            'ALTER TABLE messages ALTER COLUMN provider_message_id DROP NOT NULL',
            'ALTER TABLE messages DROP CONSTRAINT messages_provider_id_nonblank',
            'ALTER TABLE messages ADD CONSTRAINT messages_provider_id_nonblank CHECK (provider_message_id IS NULL OR length(btrim(provider_message_id)) > 0)',
            "ALTER TABLE messages ADD CONSTRAINT messages_status_known CHECK (status IN ('received', 'pending', 'sending', 'accepted', 'failed', 'uncertain'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_inbound_shape CHECK (direction <> 'inbound' OR (status = 'received' AND provider_message_id IS NOT NULL))",
            "ALTER TABLE messages ADD CONSTRAINT messages_outbound_shape CHECK (direction <> 'outbound' OR status <> 'received')",
            "ALTER TABLE messages ADD CONSTRAINT messages_accepted_has_id CHECK (status <> 'accepted' OR provider_message_id IS NOT NULL)",
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        DB::table('messages')->where('direction', 'outbound')->whereNull('provider_message_id')->delete();
        foreach (['messages_accepted_has_id', 'messages_outbound_shape', 'messages_inbound_shape', 'messages_status_known', 'messages_provider_id_nonblank'] as $constraint) {
            DB::statement("ALTER TABLE messages DROP CONSTRAINT {$constraint}");
        }
        DB::statement('ALTER TABLE messages ALTER COLUMN provider_message_id SET NOT NULL');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_provider_id_nonblank CHECK (length(btrim(provider_message_id)) > 0)');
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropUnique(['business_id', 'idempotency_key']);
            $table->dropIndex(['status', 'direction']);
            $table->dropColumn(['status', 'idempotency_key', 'error_code', 'error_detail', 'send_started_at', 'accepted_at']);
        });
    }
};
