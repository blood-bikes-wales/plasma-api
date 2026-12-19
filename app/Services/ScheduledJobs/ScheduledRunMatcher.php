<?php

namespace App\Services\ScheduledJobs;

use App\Enums\Weekday;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleDay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Which schedules run on a London calendar date. A single date always runs.
 * A bank holiday is its own day type: only schedules with runs_bank_holidays
 * run on it, whatever weekdays they also have.
 */
final class ScheduledRunMatcher
{
    /**
     * Relations the instantiator needs, loaded once for every matching schedule.
     *
     * @var list<string>
     */
    public const array RELATIONS = [
        'days',
        'serviceAreas',
        'jobs.senderParty',
        'jobs.motherParty',
        'jobs.collectionPlace',
        'jobs.deliveryPlace',
    ];

    public function __construct(private readonly BankHolidayCalendar $bankHolidays) {}

    /**
     * @throws BankHolidayCalendarUnavailableException
     */
    public function matches(ScheduledJobSchedule $schedule, CarbonImmutable $date): bool
    {
        if (! $schedule->active) {
            return false;
        }

        if ($schedule->runs_on_date?->toDateString() === $date->toDateString()) {
            return true;
        }

        if ($this->bankHolidays->isBankHoliday($date)) {
            return $schedule->runs_bank_holidays;
        }

        return $schedule->days->contains(
            static fn (ScheduledJobScheduleDay $day): bool => $day->day_of_week instanceof Weekday
                && $day->day_of_week->value === $date->dayOfWeekIso,
        );
    }

    /**
     * Active schedules that run on the date, ordered by name.
     *
     * @return Collection<int, ScheduledJobSchedule>
     *
     * @throws BankHolidayCalendarUnavailableException
     */
    public function matching(CarbonImmutable $date): Collection
    {
        // Fail closed before reading schedules when the year is not covered.
        $this->bankHolidays->isBankHoliday($date);

        return ScheduledJobSchedule::query()
            ->active()
            ->with(self::RELATIONS)
            ->orderByRaw('lower(name)')
            ->orderBy('id')
            ->get()
            ->filter(fn (ScheduledJobSchedule $schedule): bool => $this->matches($schedule, $date))
            ->values();
    }
}
