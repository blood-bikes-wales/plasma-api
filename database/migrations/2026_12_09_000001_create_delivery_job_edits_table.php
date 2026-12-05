<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Immutable audit of authorised job field corrections.
 *
 * Predicate: a row means actor edited this delivery request (optionally via a
 * specific leg) at created_at, changing the listed fields (with an optional
 * correction reason when a recorded collection/delivery value was changed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_job_edits', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('delivery_request_id')
                ->constrained('delivery_requests')
                ->cascadeOnDelete();
            $table->foreignUuid('delivery_leg_id')
                ->nullable()
                ->constrained('delivery_legs')
                ->nullOnDelete();
            $table->foreignUuid('actor_user_id')
                ->constrained('users')
                ->restrictOnDelete();
            $table->string('correction_reason', 1000)->nullable();
            $table->json('changes');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['delivery_request_id', 'created_at']);
            $table->index('delivery_leg_id');
        });

        MigrationHelper::setUuidPrimaryKeyDefault('delivery_job_edits');
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_job_edits');
    }
};
