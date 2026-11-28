<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 7:
 *  - response mode per number: "manual" (default, nothing automatic) or
 *    "static" (send welcome_message, at most once per conversation per cooldown);
 *  - messages.origin: who created an outbound message (manual, auto_welcome);
 *  - delivery statuses from the provider: sent, delivered, read (and failed),
 *    with timestamps; they only move forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_connections', function (Blueprint $table): void {
            $table->string('response_mode', 16)->default('manual');
            $table->text('welcome_message')->nullable();
        });

        Schema::table('messages', function (Blueprint $table): void {
            $table->string('origin', 32)->nullable()->after('direction');
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->index(['conversation_id', 'origin', 'created_at']);
        });

        foreach ([
            "ALTER TABLE channel_connections ADD CONSTRAINT connections_response_mode_known CHECK (response_mode IN ('manual', 'static'))",
            "ALTER TABLE channel_connections ADD CONSTRAINT connections_static_needs_welcome CHECK (response_mode <> 'static' OR (welcome_message IS NOT NULL AND length(btrim(welcome_message)) > 0))",
            'ALTER TABLE messages DROP CONSTRAINT messages_status_known',
            "ALTER TABLE messages ADD CONSTRAINT messages_status_known CHECK (status IN ('received', 'pending', 'sending', 'accepted', 'sent', 'delivered', 'read', 'failed', 'uncertain'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_origin_known CHECK (origin IS NULL OR origin IN ('manual', 'auto_welcome'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_origin_outbound_only CHECK (origin IS NULL OR direction = 'outbound')",
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        DB::table('messages')->whereIn('status', ['sent', 'delivered', 'read'])->update(['status' => 'accepted']);
        foreach (['messages_origin_outbound_only', 'messages_origin_known', 'messages_status_known'] as $constraint) {
            DB::statement("ALTER TABLE messages DROP CONSTRAINT {$constraint}");
        }
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_status_known CHECK (status IN ('received', 'pending', 'sending', 'accepted', 'failed', 'uncertain'))");
        DB::statement('ALTER TABLE channel_connections DROP CONSTRAINT connections_static_needs_welcome');
        DB::statement('ALTER TABLE channel_connections DROP CONSTRAINT connections_response_mode_known');
        Schema::table('messages', function (Blueprint $table): void {
            $table->dropIndex(['conversation_id', 'origin', 'created_at']);
            $table->dropColumn(['origin', 'delivered_at', 'read_at']);
        });
        Schema::table('channel_connections', fn (Blueprint $table) => $table->dropColumn(['response_mode', 'welcome_message']));
    }
};
