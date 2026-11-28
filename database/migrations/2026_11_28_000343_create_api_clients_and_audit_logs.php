<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 8A:
 *  - api_clients: callers of the versioned API (first: the Chévere IA
 *    dashboard). Only a SHA-256 hash of the token is stored; scopes limit what
 *    a client may do; business_id, when set, limits it to one business.
 *  - audit_logs: who changed businesses, numbers, tokens and reply settings
 *    (API client or command line). Never contains secrets.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_clients', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('name', 120);
            $table->string('token_prefix', 12);
            $table->char('token_hash', 64)->unique();
            $table->jsonb('scopes');
            $table->foreignUlid('business_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('actor_type', 16);
            $table->string('actor_id', 26)->nullable();
            $table->string('actor_name', 120);
            $table->ulid('business_id')->nullable();   // no foreign key: history outlives what it describes
            $table->string('action', 64);
            $table->jsonb('details');
            $table->timestampTz('created_at');
            $table->index(['business_id', 'created_at']);
        });

        foreach ([
            "ALTER TABLE api_clients ADD CONSTRAINT api_clients_scopes_array CHECK (jsonb_typeof(scopes) = 'array')",
            "ALTER TABLE api_clients ADD CONSTRAINT api_clients_hash_format CHECK (token_hash ~ '^[0-9a-f]{64}$')",
            "ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_actor_known CHECK (actor_type IN ('api_client', 'cli'))",
            "ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_details_object CHECK (jsonb_typeof(details) = 'object')",
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('api_clients');
    }
};
