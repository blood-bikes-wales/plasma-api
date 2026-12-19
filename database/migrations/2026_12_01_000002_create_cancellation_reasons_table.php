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
        Schema::create('cancellation_reasons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
        });

        MigrationHelper::setUuidPrimaryKeyDefault('cancellation_reasons');

        DB::statement(
            'CREATE UNIQUE INDEX cancellation_reasons_name_lower_unique ON cancellation_reasons (LOWER(name))',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('cancellation_reasons');
    }
};
