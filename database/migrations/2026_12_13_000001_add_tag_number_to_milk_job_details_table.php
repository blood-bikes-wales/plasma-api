<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('milk_job_details', function (Blueprint $table) {
            $table->string('tag_number')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('milk_job_details', function (Blueprint $table) {
            $table->dropColumn('tag_number');
        });
    }
};
