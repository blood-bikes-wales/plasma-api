<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user preferred order for job lists. Absent settings row still means
 * createdAt, newest first.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->string('job_list_sort')->default('createdAt')->after('show_completed_jobs');
            $table->string('job_list_sort_direction')->default('newest')->after('job_list_sort');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn(['job_list_sort', 'job_list_sort_direction']);
        });
    }
};
