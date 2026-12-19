<?php

namespace Tests\Unit\Services\ScheduledJobs;

use App\Enums\Weekday;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleDay;
use App\Services\ScheduledJobs\BankHolidayCalendarUnavailableException;
use App\Services\ScheduledJobs\ScheduledRunMatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduledRunMatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_schedule_runs_on_its_listed_weekdays_only(): void
    {
        $schedule = $this->schedule([Weekday::Monday, Weekday::Wednesday]);

        $this->assertTrue($this->runsOn($schedule, '2026-12-14')); // Monday
        $this->assertFalse($this->runsOn($schedule, '2026-12-15')); // Tuesday
        $this->assertTrue($this->runsOn($schedule, '2026-12-16')); // Wednesday
    }

    public function test_a_bank_holiday_suppresses_the_weekday(): void
    {
        $schedule = $this->schedule([Weekday::Monday]);

        // Monday 28 December 2026 is the substitute Boxing Day.
        $this->assertFalse($this->runsOn($schedule, '2026-12-28'));
    }

    public function test_the_bank_holiday_flag_runs_on_any_bank_holiday(): void
    {
        $schedule = $this->schedule([], ['runs_bank_holidays' => true]);

        $this->assertTrue($this->runsOn($schedule, '2026-12-25'));
        $this->assertTrue($this->runsOn($schedule, '2026-12-28'));
        $this->assertFalse($this->runsOn($schedule, '2026-12-29'));
    }

    public function test_a_single_date_always_runs(): void
    {
        $schedule = $this->schedule([], ['runs_on_date' => '2026-12-25']);

        $this->assertTrue($this->runsOn($schedule, '2026-12-25'));
        $this->assertFalse($this->runsOn($schedule, '2026-12-24'));
    }

    public function test_an_inactive_schedule_never_runs(): void
    {
        $schedule = $this->schedule([Weekday::Monday], ['active' => false, 'runs_on_date' => '2026-12-14']);

        $this->assertFalse($this->runsOn($schedule, '2026-12-14'));
    }

    public function test_a_year_without_bank_holidays_fails_closed(): void
    {
        $schedule = $this->schedule([Weekday::Monday]);

        $this->expectException(BankHolidayCalendarUnavailableException::class);

        $this->runsOn($schedule, '2031-01-06');
    }

    public function test_matching_uses_the_london_date_and_orders_by_name(): void
    {
        $sunday = $this->schedule([Weekday::Sunday], ['name' => 'beta run']);
        $alsoSunday = $this->schedule([Weekday::Sunday], ['name' => 'Alpha run']);
        $this->schedule([Weekday::Saturday], ['name' => 'Saturday run']);

        // 23:01 UTC on Saturday 24 October is 00:01 on Sunday 25 October in London.
        $london = CarbonImmutable::parse('2026-10-24T23:01:00Z')->setTimezone('Europe/London')->startOfDay();

        $this->assertSame(
            [$alsoSunday->id, $sunday->id],
            $this->matcher()->matching($london)->pluck('id')->all(),
        );
    }

    /**
     * @param  list<Weekday>  $days
     * @param  array<string, mixed>  $attributes
     */
    private function schedule(array $days, array $attributes = []): ScheduledJobSchedule
    {
        $schedule = ScheduledJobSchedule::factory()->create($attributes);
        $schedule->days()->delete();
        foreach ($days as $day) {
            ScheduledJobScheduleDay::query()->create([
                'scheduled_job_schedule_id' => $schedule->id,
                'day_of_week' => $day,
            ]);
        }

        return $schedule->fresh(['days']) ?? $schedule;
    }

    private function runsOn(ScheduledJobSchedule $schedule, string $date): bool
    {
        return $this->matcher()->matches($schedule, CarbonImmutable::parse($date, 'Europe/London'));
    }

    private function matcher(): ScheduledRunMatcher
    {
        return $this->app->make(ScheduledRunMatcher::class);
    }
}
