<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per schedule per London date that the nightly run (PLM-47) or the
        // controller (PLM-48) handled, with the outcome. The unique key is what stops
        // a schedule being instantiated twice for the same date.
        Schema::create('scheduled_job_schedule_runs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_id')
                ->nullable()
                ->constrained('scheduled_job_schedules', 'id', 'sjs_runs_schedule_fk')
                ->nullOnDelete();
            $table->string('schedule_name');
            $table->date('run_date');
            $table->string('outcome');
            $table->string('rota_title')->nullable();
            $table->text('detail')->nullable();
            $table->string('source');
            $table->foreignUuid('created_by_user_id')
                ->constrained('users', 'id', 'sjs_runs_user_fk')
                ->restrictOnDelete();
            $table->timestamps();

            $table->unique(['schedule_id', 'run_date'], 'sjs_runs_schedule_date_unique');
            $table->index(['run_date', 'outcome'], 'sjs_runs_date_outcome_idx');
        });

        // Which live request a run created for which template job. Its presence is
        // what marks a live job as coming from a scheduled run (and so its rota title).
        Schema::create('scheduled_job_schedule_run_requests', function (Blueprint $table) {
            $table->foreignUuid('delivery_request_id')
                ->primary()
                ->constrained('delivery_requests', 'id', 'sjs_run_requests_request_fk')
                ->cascadeOnDelete();
            $table->foreignUuid('run_id')
                ->constrained('scheduled_job_schedule_runs', 'id', 'sjs_run_requests_run_fk')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('position');

            $table->unique(['run_id', 'position'], 'sjs_run_requests_run_position_unique');
            $table->index('run_id', 'sjs_run_requests_run_idx');
        });

        MigrationHelper::setUuidPrimaryKeyDefault('scheduled_job_schedule_runs');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_job_schedule_run_requests');
        Schema::dropIfExists('scheduled_job_schedule_runs');
    }
};
