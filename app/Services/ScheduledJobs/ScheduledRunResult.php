<?php

namespace App\Services\ScheduledJobs;

use App\Enums\ScheduledRunOutcome;

/**
 * What the nightly run did (or, on a dry run, would do) with one schedule.
 */
final readonly class ScheduledRunResult
{
    /**
     * @param  list<string>  $requestIds
     */
    public function __construct(
        public string $scheduleId,
        public string $scheduleName,
        public ScheduledRunOutcome $outcome,
        public ?string $detail = null,
        public bool $alreadyProcessed = false,
        public bool $dryRun = false,
        public array $requestIds = [],
    ) {}

    public function label(): string
    {
        $label = $this->outcome->value;
        if ($this->alreadyProcessed) {
            return "{$label} (already processed)";
        }

        return $this->dryRun ? "would be {$label}" : $label;
    }
}
