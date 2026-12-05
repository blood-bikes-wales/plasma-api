<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Three Rings roster window snapped at logon (current or next upcoming shift).
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('operational_shifts', function (Blueprint $table) {
            $table->timestamp('roster_starts_at')->nullable()->after('shift_type');
            $table->timestamp('roster_ends_at')->nullable()->after('roster_starts_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('operational_shifts', function (Blueprint $table) {
            $table->dropColumn(['roster_starts_at', 'roster_ends_at']);
        });
    }
};
