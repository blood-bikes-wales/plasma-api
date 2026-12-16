<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The template header for a recurring run (PLM-46). Trustee/admin-managed. A
        // schedule only produces jobs once PLM-47/48 instantiate it; nothing here is
        // allocatable on its own.
        Schema::create('scheduled_job_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            // Bank holidays and an optional single extra date sit on the header;
            // weekday membership is a separate fact in scheduled_job_schedule_days.
            $table->boolean('runs_bank_holidays')->default(false);
            $table->date('runs_on_date')->nullable();
            // Provisional: free text until the Three Rings rota-matching mechanism
            // (PLM-47) settles which shift field this should validate against.
            $table->string('rota_title')->nullable();
            $table->boolean('active')->default(true);
            $table->foreignUuid('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['active', 'name']);
        });

        // Predicate: this schedule runs on this ISO weekday (1=Mon … 7=Sun).
        // Combinable with runs_bank_holidays / runs_on_date on the header.
        Schema::create('scheduled_job_schedule_days', function (Blueprint $table) {
            $table->foreignUuid('scheduled_job_schedule_id')
                ->constrained('scheduled_job_schedules')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->primary(
                ['scheduled_job_schedule_id', 'day_of_week'],
                'scheduled_job_schedule_days_pk',
            );
        });

        Schema::create('scheduled_job_schedule_service_areas', function (Blueprint $table) {
            $table->foreignUuid('scheduled_job_schedule_id')
                ->constrained('scheduled_job_schedules')
                ->cascadeOnDelete();
            $table->foreignUuid('service_area_id')
                ->constrained('service_areas')
                ->restrictOnDelete();
            $table->primary(
                ['scheduled_job_schedule_id', 'service_area_id'],
                'scheduled_job_schedule_service_areas_pk',
            );
        });

        // One "fixed job" under a schedule: the same facts as a live standard or milk
        // job, minus scheduledCollectionAt/plannedRiderId (irrelevant to a template),
        // plus its own pickup time.
        Schema::create('scheduled_job_schedule_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('schedule_id')
                ->constrained('scheduled_job_schedules')
                ->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(1);
            $table->string('job_type')->default('standard');
            $table->time('pickup_time')->nullable();
            $table->foreignUuid('sender_party_id')->constrained('parties')->restrictOnDelete();
            $table->foreignUuid('mother_party_id')
                ->nullable()
                ->constrained('parties')
                ->restrictOnDelete();
            $table->unsignedInteger('milk_millilitres')->nullable();
            $table->boolean('is_bereavement')->default(false);
            $table->foreignUuid('collection_place_id')->constrained('places')->restrictOnDelete();
            $table->foreignUuid('delivery_place_id')->constrained('places')->restrictOnDelete();
            $table->text('collection_notes')->nullable();
            $table->text('delivery_notes')->nullable();
            $table->foreignUuid('collection_blood_bike_group_id')
                ->nullable()
                ->constrained('blood_bike_groups')
                ->restrictOnDelete();
            $table->foreignUuid('delivery_blood_bike_group_id')
                ->nullable()
                ->constrained('blood_bike_groups')
                ->restrictOnDelete();
            $table->foreignUuid('content_type_id')
                ->nullable()
                ->constrained('job_content_types')
                ->nullOnDelete();
            $table->text('content_label_snapshot');
            $table->text('other_contents')->nullable();
            $table->timestamps();

            $table->index(['schedule_id', 'position']);
        });

        MigrationHelper::setUuidPrimaryKeyDefault('scheduled_job_schedules');
        MigrationHelper::setUuidPrimaryKeyDefault('scheduled_job_schedule_jobs');
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_job_schedule_jobs');
        Schema::dropIfExists('scheduled_job_schedule_service_areas');
        Schema::dropIfExists('scheduled_job_schedule_days');
        Schema::dropIfExists('scheduled_job_schedules');
    }
};
