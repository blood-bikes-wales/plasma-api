<?php

namespace App\Services\ScheduledJobs;

use RuntimeException;

final class BankHolidayCalendarUnavailableException extends RuntimeException
{
    public static function forYear(int $year): self
    {
        return new self(sprintf(
            'No bank holidays are configured for %d. Add them to config/scheduled_jobs.php.',
            $year,
        ));
    }
}
