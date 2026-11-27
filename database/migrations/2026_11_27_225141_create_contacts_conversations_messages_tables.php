<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts, their channel identities, conversations and messages. Every row
 * carries business_id and the foreign keys include it (composite keys), so the
 * database itself refuses a conversation pointing to another business's contact
 * or a message landing in another business's conversation.
 *
 * Provider message IDs are unique per business and provider: replays and
 * concurrent workers cannot store the same message twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Allow (id, business_id) to be referenced by tenant-safe composite keys.
        DB::statement('ALTER TABLE channel_connections ADD CONSTRAINT channel_connections_id_business_unique UNIQUE (id, business_id)');

        Schema::create('contacts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('business_id')->constrained()->restrictOnDelete();
            $table->string('display_name', 120)->nullable();
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampsTz();
            $table->unique(['id', 'business_id']);
            $table->index('business_id');
        });

        Schema::create('contact_identities', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('business_id');
            $table->ulid('contact_id');
            $table->string('provider', 32);
            $table->string('external_id', 64);   // WhatsApp: wa_id
            $table->string('profile_name', 120)->nullable();
            $table->timestampsTz();
            $table->unique(['business_id', 'provider', 'external_id']);
            $table->index('contact_id');
        });

        Schema::create('conversations', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('business_id');
            $table->ulid('channel_connection_id');
            $table->ulid('contact_id');
            $table->string('status', 16)->default('open');
            $table->timestampTz('last_inbound_at')->nullable();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampsTz();
            $table->unique(['channel_connection_id', 'contact_id']);
            $table->unique(['id', 'business_id']);
            $table->index(['business_id', 'last_message_at']);
        });

        Schema::create('messages', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->ulid('business_id');
            $table->ulid('conversation_id');
            $table->string('provider', 32);
            $table->string('provider_message_id', 128);
            $table->string('direction', 8);
            $table->string('type', 32);
            $table->text('body')->nullable();      // encrypted
            $table->text('content')->nullable();   // encrypted JSON (media ids, captions, locations…)
            $table->timestampTz('sent_at');         // provider timestamp
            $table->foreignUlid('webhook_event_id')->nullable()->constrained()->nullOnDelete();
            $table->timestampsTz();
            $table->unique(['business_id', 'provider', 'provider_message_id']);
            $table->index(['conversation_id', 'sent_at']);
        });

        foreach ([
            'ALTER TABLE contact_identities ADD CONSTRAINT contact_identities_contact_fk FOREIGN KEY (contact_id, business_id) REFERENCES contacts (id, business_id) ON DELETE RESTRICT',
            'ALTER TABLE conversations ADD CONSTRAINT conversations_contact_fk FOREIGN KEY (contact_id, business_id) REFERENCES contacts (id, business_id) ON DELETE RESTRICT',
            'ALTER TABLE conversations ADD CONSTRAINT conversations_connection_fk FOREIGN KEY (channel_connection_id, business_id) REFERENCES channel_connections (id, business_id) ON DELETE RESTRICT',
            'ALTER TABLE messages ADD CONSTRAINT messages_conversation_fk FOREIGN KEY (conversation_id, business_id) REFERENCES conversations (id, business_id) ON DELETE RESTRICT',
            "ALTER TABLE contact_identities ADD CONSTRAINT contact_identities_provider_known CHECK (provider IN ('whatsapp'))",
            "ALTER TABLE contact_identities ADD CONSTRAINT contact_identities_external_id_digits CHECK (external_id ~ '^[0-9]{5,64}$')",
            "ALTER TABLE conversations ADD CONSTRAINT conversations_status_known CHECK (status IN ('open', 'closed'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_provider_known CHECK (provider IN ('whatsapp'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_direction_known CHECK (direction IN ('inbound', 'outbound'))",
            "ALTER TABLE messages ADD CONSTRAINT messages_type_format CHECK (type ~ '^[a-z_]{1,32}$')",
            'ALTER TABLE messages ADD CONSTRAINT messages_provider_id_nonblank CHECK (length(btrim(provider_message_id)) > 0)',
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
        Schema::dropIfExists('contact_identities');
        Schema::dropIfExists('contacts');
        DB::statement('ALTER TABLE channel_connections DROP CONSTRAINT channel_connections_id_business_unique');
    }
};
