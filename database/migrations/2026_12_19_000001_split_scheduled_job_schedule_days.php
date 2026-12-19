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
 * before the columns are dropped. Safe to re-run if a previous attempt
 * created the days table and then failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('scheduled_job_schedule_days')) {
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
        }

        if (Schema::hasColumn('scheduled_job_schedules', 'runs_weekdays')) {
            $this->backfillDaysFromFlags();
            $this->dropLegacyDayFlags();
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('scheduled_job_schedules', 'runs_weekdays')) {
            Schema::table('scheduled_job_schedules', function (Blueprint $table) {
                $table->boolean('runs_weekdays')->default(false);
                $table->boolean('runs_saturday')->default(false);
                $table->boolean('runs_sunday')->default(false);
            });
        }

        if (Schema::hasTable('scheduled_job_schedule_days')) {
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
        }

        Schema::dropIfExists('scheduled_job_schedule_days');
    }

    private function backfillDaysFromFlags(): void
    {
        $existing = DB::table('scheduled_job_schedule_days')
            ->select(['scheduled_job_schedule_id', 'day_of_week'])
            ->get()
            ->map(static fn (object $row): string => $row->scheduled_job_schedule_id.':'.$row->day_of_week)
            ->all();
        $existingLookup = array_fill_keys($existing, true);

        $rows = DB::table('scheduled_job_schedules')
            ->select(['id', 'runs_weekdays', 'runs_saturday', 'runs_sunday'])
            ->get()
            ->flatMap(fn (object $schedule): array => $this->dayRows($schedule))
            ->reject(static fn (array $row): bool => isset($existingLookup[$row['scheduled_job_schedule_id'].':'.$row['day_of_week']]))
            ->values()
            ->all();

        if ($rows === []) {
            return;
        }

        DB::table('scheduled_job_schedule_days')->insert($rows);
    }

    private function dropLegacyDayFlags(): void
    {
        $columns = array_values(array_filter(
            ['runs_weekdays', 'runs_saturday', 'runs_sunday'],
            static fn (string $column): bool => Schema::hasColumn('scheduled_job_schedules', $column),
        ));

        if ($columns === []) {
            return;
        }

        Schema::table('scheduled_job_schedules', function (Blueprint $table) use ($columns) {
            $table->dropColumn($columns);
        });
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
