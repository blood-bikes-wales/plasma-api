<?php

namespace App\Console\Commands;

use App\Enums\ScheduledRunOutcome;
use App\Models\ScheduledJobScheduleRun;
use App\Services\ScheduledJobs\BankHolidayCalendarUnavailableException;
use App\Services\ScheduledJobs\NightlyScheduledRunService;
use App\Services\ScheduledJobs\ScheduledRunResult;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Run nightly at 00:01 Europe/London by Cloud Scheduler through the
 * plasma-api-scheduled-jobs Cloud Run Job, not by the Laravel scheduler.
 */
final class InstantiateScheduledJobs extends Command
{
    protected $signature = 'scheduled-jobs:instantiate
        {--date= : London date to run for (YYYY-MM-DD); defaults to today}
        {--schedule=* : Only these schedule ids}
        {--retry : Re-attempt schedules recorded as skipped or failed for the date}
        {--dry-run : Report what would happen without writing anything}';

    protected $description = "Create today's jobs from scheduled runs and assign them to the rostered rider";

    public function handle(NightlyScheduledRunService $runs): int
    {
        $zone = (string) config('scheduled_jobs.timezone', 'Europe/London');
        $dateOption = $this->option('date');

        try {
            $date = is_string($dateOption) && $dateOption !== ''
                ? CarbonImmutable::createFromFormat('!Y-m-d', $dateOption, $zone)
                : CarbonImmutable::now($zone)->startOfDay();
        } catch (Throwable) {
            $date = false;
        }
        if (! $date instanceof CarbonImmutable || ($dateOption !== null && $date->toDateString() !== $dateOption)) {
            $this->error('--date must be a date in the form YYYY-MM-DD.');

            return self::INVALID;
        }

        /** @var list<string> $scheduleIds */
        $scheduleIds = array_values(array_filter(
            (array) $this->option('schedule'),
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        ));
        $dryRun = (bool) $this->option('dry-run');

        try {
            $results = $runs->run($date, (bool) $this->option('retry'), $dryRun, $scheduleIds);
        } catch (BankHolidayCalendarUnavailableException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Scheduled runs for {$date->toDateString()}".($dryRun ? ' (dry run)' : '').':');
        if ($results === []) {
            $this->line('No schedules run on this date.');
        } else {
            $this->table(
                ['Schedule', 'Outcome', 'Detail'],
                array_map(static fn (ScheduledRunResult $result): array => [
                    $result->scheduleName,
                    $result->label(),
                    $result->detail ?? '',
                ], $results),
            );
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        $failed = ScheduledJobScheduleRun::query()
            ->whereDate('run_date', $date->toDateString())
            ->where('outcome', ScheduledRunOutcome::Failed)
            ->when($scheduleIds !== [], static fn ($query) => $query->whereIn('schedule_id', $scheduleIds))
            ->count();

        if ($failed > 0) {
            $this->error("{$failed} scheduled run(s) failed for {$date->toDateString()}.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
