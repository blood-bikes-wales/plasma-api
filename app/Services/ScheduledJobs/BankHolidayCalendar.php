<?php

namespace App\Services\ScheduledJobs;

use Carbon\CarbonInterface;

/**
 * England and Wales bank holidays from config/scheduled_jobs.php.
 */
final class BankHolidayCalendar
{
    /**
     * @throws BankHolidayCalendarUnavailableException when the date's year has no entries
     */
    public function isBankHoliday(CarbonInterface $date): bool
    {
        $dates = $this->dates();
        $year = (string) $date->year;

        $yearIsCovered = array_filter($dates, static fn (string $holiday): bool => str_starts_with($holiday, $year.'-')) !== [];
        if (! $yearIsCovered) {
            throw BankHolidayCalendarUnavailableException::forYear($date->year);
        }

        return in_array($date->toDateString(), $dates, true);
    }

    /**
     * @return list<string>
     */
    private function dates(): array
    {
        return array_values(array_map('strval', (array) config('scheduled_jobs.bank_holidays', [])));
    }
}
