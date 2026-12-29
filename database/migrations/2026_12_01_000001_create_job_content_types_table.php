<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_content_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
        });

        MigrationHelper::setUuidPrimaryKeyDefault('job_content_types');

        // Names are unique ignoring case ("milk" and "Milk" are the same entry).
        // An expression index works on PostgreSQL and SQLite.
        DB::statement('CREATE UNIQUE INDEX job_content_types_name_lower_unique ON job_content_types (LOWER(name))');
    }

    public function down(): void
    {
        Schema::dropIfExists('job_content_types');
    }
};
