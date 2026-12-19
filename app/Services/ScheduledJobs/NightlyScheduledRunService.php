<?php

namespace App\Services\ScheduledJobs;

use App\Enums\ScheduledRunOutcome;
use App\Enums\ScheduledRunSource;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleRun;
use App\Models\User;
use App\Services\Riders\RiderResolver;
use App\Services\ThreeRings\Data\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The 00:01 job: for each schedule that runs today, find the one rider on its
 * Three Rings rota and create its jobs for them. Anything less certain is
 * recorded and left for the desk.
 */
final class NightlyScheduledRunService
{
    public function __construct(
        private readonly ScheduledRunMatcher $matcher,
        private readonly RotaRosterLookup $roster,
        private readonly RiderResolver $riders,
        private readonly ScheduledRunInstantiator $instantiator,
        private readonly SystemUser $systemUser,
    ) {}

    /**
     * @param  list<string>  $onlyScheduleIds
     * @return list<ScheduledRunResult>
     *
     * @throws BankHolidayCalendarUnavailableException
     */
    public function run(
        CarbonImmutable $date,
        bool $retry = false,
        bool $dryRun = false,
        array $onlyScheduleIds = [],
    ): array {
        try {
            $schedules = $this->matcher->matching($date);
        } catch (BankHolidayCalendarUnavailableException $exception) {
            Log::error('Scheduled runs not processed: bank holiday calendar unavailable.', [
                'run_date' => $date->toDateString(),
                'exception' => $exception,
            ]);

            throw $exception;
        }

        if ($onlyScheduleIds !== []) {
            $wanted = array_map(strtolower(...), $onlyScheduleIds);
            $schedules = $schedules
                ->filter(static fn (ScheduledJobSchedule $schedule): bool => in_array(strtolower($schedule->id), $wanted, true))
                ->values();
        }

        $existing = ScheduledJobScheduleRun::query()
            ->whereDate('run_date', $date->toDateString())
            ->whereIn('schedule_id', $schedules->pluck('id'))
            ->get()
            ->keyBy('schedule_id');

        $results = [];
        $pending = [];
        foreach ($schedules as $schedule) {
            $run = $existing->get($schedule->id);
            if ($run instanceof ScheduledJobScheduleRun
                && (! $retry || $run->outcome === ScheduledRunOutcome::Instantiated)
            ) {
                $results[] = $this->alreadyProcessed($schedule, $date, $run->outcome);

                continue;
            }

            $pending[] = $schedule;
        }

        if ($pending === []) {
            return $results;
        }

        $actor = $dryRun ? null : $this->systemUser->resolve();
        [$shifts, $rosterError] = $this->shifts($pending, $date);

        foreach ($pending as $schedule) {
            $results[] = $this->handle($schedule, $date, $shifts, $rosterError, $actor);
        }

        return $results;
    }

    /**
     * One Three Rings call for every schedule, made outside any transaction.
     *
     * @param  list<ScheduledJobSchedule>  $schedules
     * @return array{0: Collection<int, Shift>, 1: ?Throwable}
     */
    private function shifts(array $schedules, CarbonImmutable $date): array
    {
        $needsRoster = array_filter(
            $schedules,
            static fn (ScheduledJobSchedule $schedule): bool => trim((string) $schedule->rota_title) !== '',
        );
        if ($needsRoster === []) {
            return [collect(), null];
        }

        try {
            return [$this->roster->shiftsStartingOn($date), null];
        } catch (Throwable $exception) {
            Log::error('Scheduled runs: Three Rings shifts unavailable.', [
                'run_date' => $date->toDateString(),
                'exception' => $exception,
            ]);

            return [collect(), $exception];
        }
    }

    /**
     * @param  Collection<int, Shift>  $shifts
     */
    private function handle(
        ScheduledJobSchedule $schedule,
        CarbonImmutable $date,
        Collection $shifts,
        ?Throwable $rosterError,
        ?User $actor,
    ): ScheduledRunResult {
        $rotaTitle = trim((string) $schedule->rota_title);
        if ($rotaTitle === '') {
            return $this->notInstantiated(
                $schedule, $date, $actor, ScheduledRunOutcome::SkippedNoRotaTitle, null,
                'The schedule has no Three Rings rota name.',
            );
        }

        if ($rosterError !== null) {
            return $this->notInstantiated(
                $schedule, $date, $actor, ScheduledRunOutcome::Failed, $rotaTitle,
                'Three Rings shifts were unavailable: '.$rosterError->getMessage(),
            );
        }

        $label = $this->roster->matchedLabel($shifts, $rotaTitle) ?? $rotaTitle;
        $volunteerIds = $this->roster->volunteerIdsOnRota($shifts, $rotaTitle);

        if ($volunteerIds === []) {
            return $this->notInstantiated(
                $schedule, $date, $actor, ScheduledRunOutcome::SkippedNoRider, $label,
                "Nobody is on the \"{$label}\" rota.",
            );
        }

        if (count($volunteerIds) > 1) {
            return $this->notInstantiated(
                $schedule, $date, $actor, ScheduledRunOutcome::SkippedMultipleRiders, $label,
                'More than one volunteer is on the rota: '.implode(', ', $volunteerIds).'.',
            );
        }

        $volunteerId = $volunteerIds[0];
        if ($actor === null) {
            return new ScheduledRunResult(
                $schedule->id,
                $schedule->name,
                ScheduledRunOutcome::Instantiated,
                "Volunteer {$volunteerId}.",
                dryRun: true,
            );
        }

        try {
            $rider = $this->riders->fromExternalId($volunteerId);
            $run = $this->instantiator->instantiate(
                $schedule, $date, $rider, $label, ScheduledRunSource::System, $actor,
            );
        } catch (ScheduledRunAlreadyInstantiatedException|UniqueConstraintViolationException) {
            return $this->alreadyProcessed($schedule, $date, ScheduledRunOutcome::Instantiated);
        } catch (Throwable $exception) {
            Log::error('Scheduled run failed.', [
                'schedule_id' => $schedule->id,
                'run_date' => $date->toDateString(),
                'rider_external_id' => $volunteerId,
                'exception' => $exception,
            ]);

            return $this->notInstantiated(
                $schedule, $date, $actor, ScheduledRunOutcome::Failed, $label,
                $this->failureDetail($volunteerId, $exception),
            );
        }

        $requestIds = $run->requests->pluck('delivery_request_id')->values()->all();
        Log::info('Scheduled run instantiated.', [
            'schedule_id' => $schedule->id,
            'run_date' => $date->toDateString(),
            'rider_external_id' => $volunteerId,
            'request_ids' => $requestIds,
        ]);

        return new ScheduledRunResult(
            $schedule->id,
            $schedule->name,
            ScheduledRunOutcome::Instantiated,
            "Assigned to {$rider->name}.",
            requestIds: $requestIds,
        );
    }

    private function notInstantiated(
        ScheduledJobSchedule $schedule,
        CarbonImmutable $date,
        ?User $actor,
        ScheduledRunOutcome $outcome,
        ?string $rotaTitle,
        string $detail,
    ): ScheduledRunResult {
        if ($actor !== null) {
            $run = $this->instantiator->recordNotInstantiated(
                $schedule, $date, $outcome, $rotaTitle, $detail, ScheduledRunSource::System, $actor,
            );
            if ($run->outcome === ScheduledRunOutcome::Instantiated) {
                return $this->alreadyProcessed($schedule, $date, ScheduledRunOutcome::Instantiated);
            }

            if ($outcome !== ScheduledRunOutcome::Failed) {
                Log::info('Scheduled run skipped: '.$detail, [
                    'schedule_id' => $schedule->id,
                    'run_date' => $date->toDateString(),
                    'outcome' => $outcome->value,
                ]);
            }
        }

        return new ScheduledRunResult(
            $schedule->id,
            $schedule->name,
            $outcome,
            $detail,
            dryRun: $actor === null,
        );
    }

    private function alreadyProcessed(
        ScheduledJobSchedule $schedule,
        CarbonImmutable $date,
        ScheduledRunOutcome $outcome,
    ): ScheduledRunResult {
        Log::info('Scheduled run already processed.', [
            'schedule_id' => $schedule->id,
            'run_date' => $date->toDateString(),
            'outcome' => $outcome->value,
        ]);

        return new ScheduledRunResult(
            $schedule->id,
            $schedule->name,
            $outcome,
            alreadyProcessed: true,
        );
    }

    private function failureDetail(int $volunteerId, Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return "Volunteer {$volunteerId} could not be used: ".implode(' ', $exception->validator->errors()->all());
        }

        return $exception->getMessage() !== ''
            ? $exception->getMessage()
            : $exception::class;
    }
}
