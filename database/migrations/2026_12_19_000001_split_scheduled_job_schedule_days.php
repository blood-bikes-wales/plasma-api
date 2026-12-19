<?php

use App\Support\Migration as MigrationHelper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Weekday membership is one fact per ISO day, not a Mon–Fri / Saturday /
 * Sunday flag bundle. Existing schedules are backfilled from those flags
 * before the columns are dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_job_schedule_days', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('scheduled_job_schedule_id')
                ->constrained('scheduled_job_schedules')
                ->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->unique(
                ['scheduled_job_schedule_id', 'day_of_week'],
                'scheduled_job_schedule_days_schedule_day_unique',
            );
        });

        MigrationHelper::setUuidPrimaryKeyDefault('scheduled_job_schedule_days');

        $rows = DB::table('scheduled_job_schedules')
            ->select(['id', 'runs_weekdays', 'runs_saturday', 'runs_sunday'])
            ->get()
            ->flatMap(fn (object $schedule): array => $this->dayRows($schedule))
            ->values()
            ->all();

        if ($rows !== []) {
            DB::table('scheduled_job_schedule_days')->insert($rows);
        }

        Schema::table('scheduled_job_schedules', function (Blueprint $table) {
            $table->dropColumn(['runs_weekdays', 'runs_saturday', 'runs_sunday']);
        });
    }

    public function down(): void
    {
        Schema::table('scheduled_job_schedules', function (Blueprint $table) {
            $table->boolean('runs_weekdays')->default(false);
            $table->boolean('runs_saturday')->default(false);
            $table->boolean('runs_sunday')->default(false);
        });

        $daysBySchedule = DB::table('scheduled_job_schedule_days')
            ->select(['scheduled_job_schedule_id', 'day_of_week'])
            ->get()
            ->groupBy('scheduled_job_schedule_id');

        foreach ($daysBySchedule as $scheduleId => $days) {
            $isoDays = $days->pluck('day_of_week')->map(static fn (mixed $day): int => (int) $day)->all();

            DB::table('scheduled_job_schedules')
                ->where('id', $scheduleId)
                ->update([
                    'runs_weekdays' => $this->hasAllWeekdays($isoDays),
                    'runs_saturday' => in_array(6, $isoDays, true),
                    'runs_sunday' => in_array(7, $isoDays, true),
                ]);
        }

        Schema::dropIfExists('scheduled_job_schedule_days');
    }

    /**
     * @return list<array{id: string, scheduled_job_schedule_id: string, day_of_week: int}>
     */
    private function dayRows(object $schedule): array
    {
        $days = array_merge(
            $this->flagIsOn($schedule->runs_weekdays) ? [1, 2, 3, 4, 5] : [],
            $this->flagIsOn($schedule->runs_saturday) ? [6] : [],
            $this->flagIsOn($schedule->runs_sunday) ? [7] : [],
        );

        return array_map(
            static fn (int $day): array => [
                'id' => (string) Str::uuid(),
                'scheduled_job_schedule_id' => $schedule->id,
                'day_of_week' => $day,
            ],
            $days,
        );
    }

    /**
     * @param  list<int>  $isoDays
     */
    private function hasAllWeekdays(array $isoDays): bool
    {
        return in_array(1, $isoDays, true)
            && in_array(2, $isoDays, true)
            && in_array(3, $isoDays, true)
            && in_array(4, $isoDays, true)
            && in_array(5, $isoDays, true);
    }

    private function flagIsOn(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
};
