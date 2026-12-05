<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Job edits may keep a Google Places id while forking address/coords so an
 * unrelated job that still points at the previous snapshot is unchanged.
 * A unique external_id made that copy-on-write impossible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->dropUnique(['external_id']);
            $table->index('external_id');
        });
    }

    public function down(): void
    {
        Schema::table('places', function (Blueprint $table) {
            $table->dropIndex(['external_id']);
            $table->unique('external_id');
        });
    }
};
