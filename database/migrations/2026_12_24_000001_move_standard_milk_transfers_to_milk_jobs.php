<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every milk transfer is a milk job; hospital-to-hospital transfers are milk jobs with no mother.
 * Only rows that already carry a milk quantity can move, since a milk job requires one.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('delivery_requests')
            ->where('job_type', 'standard')
            ->whereRaw('lower(trim(content_label_snapshot)) = ?', ['milk'])
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('milk_job_details')
                    ->whereColumn('milk_job_details.delivery_request_id', 'delivery_requests.id');
            })
            ->update(['job_type' => 'milk', 'is_bereavement' => false]);

        DB::table('scheduled_job_schedule_jobs')
            ->where('job_type', 'standard')
            ->whereRaw('lower(trim(content_label_snapshot)) = ?', ['milk'])
            ->whereNotNull('milk_millilitres')
            ->update(['job_type' => 'milk', 'mother_party_id' => null, 'is_bereavement' => false]);
    }

    /**
     * Not reversible: a moved job cannot be told apart from a milk job created with no mother.
     */
    public function down(): void {}
};
