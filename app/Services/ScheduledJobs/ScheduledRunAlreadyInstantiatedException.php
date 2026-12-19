<?php

namespace App\Services\ScheduledJobs;

use RuntimeException;

final class ScheduledRunAlreadyInstantiatedException extends RuntimeException
{
    public static function for(string $scheduleId, string $runDate): self
    {
        return new self("Scheduled run {$scheduleId} has already been created for {$runDate}.");
    }
}
