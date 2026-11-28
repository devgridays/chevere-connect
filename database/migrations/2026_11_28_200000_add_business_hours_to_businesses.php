<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Business hours per business (sent by the dashboard): time zone, up to two
 * ranges per weekday, and an optional after-hours reply. Outside hours that
 * reply replaces the welcome (origin auto_after_hours).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table): void {
            $table->string('timezone', 64)->default('America/Santo_Domingo');
            $table->jsonb('business_hours')->nullable();   // null: always open
            $table->text('after_hours_message')->nullable();
        });
        foreach ([
            "ALTER TABLE businesses ADD CONSTRAINT businesses_hours_object CHECK (business_hours IS NULL OR jsonb_typeof(business_hours) = 'object')",
            'ALTER TABLE messages DROP CONSTRAINT messages_origin_known',
            "ALTER TABLE messages ADD CONSTRAINT messages_origin_known CHECK (origin IS NULL OR origin IN ('manual', 'auto_welcome', 'auto_after_hours'))",
        ] as $statement) {
            DB::statement($statement);
        }
    }

    public function down(): void
    {
        DB::table('messages')->where('origin', 'auto_after_hours')->update(['origin' => 'auto_welcome']);
        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_origin_known');
        DB::statement("ALTER TABLE messages ADD CONSTRAINT messages_origin_known CHECK (origin IS NULL OR origin IN ('manual', 'auto_welcome'))");
        DB::statement('ALTER TABLE businesses DROP CONSTRAINT businesses_hours_object');
        Schema::table('businesses', fn (Blueprint $table) => $table->dropColumn(['timezone', 'business_hours', 'after_hours_message']));
    }
};
