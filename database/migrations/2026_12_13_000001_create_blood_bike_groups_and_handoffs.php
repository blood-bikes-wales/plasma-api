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
        Schema::create('blood_bike_groups', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 100);
            $table->boolean('active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['active', 'sort_order']);
        });

        MigrationHelper::setUuidPrimaryKeyDefault('blood_bike_groups');

        DB::statement(
            'CREATE UNIQUE INDEX blood_bike_groups_name_lower_unique ON blood_bike_groups (LOWER(name))',
        );

        Schema::create('delivery_request_blood_bike_group_handoffs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('delivery_request_id')
                ->constrained('delivery_requests')
                ->cascadeOnDelete();
            $table->string('end');
            $table->foreignUuid('blood_bike_group_id')
                ->constrained('blood_bike_groups')
                ->restrictOnDelete();
            $table->string('name_snapshot');
            $table->timestamps();

            // Short name: the auto-generated one truncates to the same 63-char
            // prefix as the delivery_request_id foreign key on Postgres.
            $table->unique(
                ['delivery_request_id', 'end'],
                'dr_bbg_handoffs_request_end_unique',
            );
        });

        MigrationHelper::setUuidPrimaryKeyDefault('delivery_request_blood_bike_group_handoffs');
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_request_blood_bike_group_handoffs');
        Schema::dropIfExists('blood_bike_groups');
    }
};
