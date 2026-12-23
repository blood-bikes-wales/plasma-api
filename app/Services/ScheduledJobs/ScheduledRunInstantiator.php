<?php

namespace App\Services\ScheduledJobs;

use App\Enums\JobType;
use App\Enums\ScheduledRunOutcome;
use App\Enums\ScheduledRunSource;
use App\Models\Party;
use App\Models\Place;
use App\Models\Rider;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleJob;
use App\Models\ScheduledJobScheduleRun;
use App\Models\ScheduledJobScheduleRunRequest;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\Jobs\DeliveryJobService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns a schedule's fixed jobs into live jobs for one London date, all or
 * nothing, and records the run. PLM-48 calls this with source Controller.
 */
final class ScheduledRunInstantiator
{
    private const int DETAIL_LIMIT = 1000;

    public function __construct(private readonly DeliveryJobService $jobs) {}

    /**
     * @throws ScheduledRunAlreadyInstantiatedException
     */
    public function instantiate(
        ScheduledJobSchedule $schedule,
        CarbonImmutable $date,
        Rider $rider,
        ?string $rotaTitle,
        ScheduledRunSource $source,
        User $actor,
    ): ScheduledJobScheduleRun {
        return DB::transaction(function () use ($schedule, $date, $rider, $rotaTitle, $source, $actor): ScheduledJobScheduleRun {
            $schedule = ScheduledJobSchedule::query()
                ->with(ScheduledRunMatcher::RELATIONS)
                ->findOrFail($schedule->id);

            $run = $this->lockedRun($schedule, $date);
            if ($run?->outcome === ScheduledRunOutcome::Instantiated) {
                throw ScheduledRunAlreadyInstantiatedException::for($schedule->id, $date->toDateString());
            }

            $run ??= new ScheduledJobScheduleRun([
                'schedule_id' => $schedule->id,
                'run_date' => $date->toDateString(),
            ]);
            $run->fill([
                'schedule_name' => $schedule->name,
                'outcome' => ScheduledRunOutcome::Instantiated,
                'rota_title' => $rotaTitle,
                'detail' => null,
                'source' => $source,
                'created_by_user_id' => $actor->id,
            ]);
            $run->save();

            $areaCodes = $schedule->serviceAreas
                ->map(static fn (ServiceArea $area): string => $area->code)
                ->values()
                ->all();

            foreach ($schedule->jobs as $index => $job) {
                $leg = $this->jobs->createForScheduledRun(
                    $actor,
                    $this->payload($job, $date, $areaCodes),
                    $rider,
                );

                ScheduledJobScheduleRunRequest::query()->create([
                    'delivery_request_id' => $leg->request_id,
                    'run_id' => $run->id,
                    'position' => $index + 1,
                ]);
            }

            return $run->load('requests');
        });
    }

    /**
     * Record a date the schedule was handled without creating jobs. An
     * instantiated run is never overwritten.
     */
    public function recordNotInstantiated(
        ScheduledJobSchedule $schedule,
        CarbonImmutable $date,
        ScheduledRunOutcome $outcome,
        ?string $rotaTitle,
        ?string $detail,
        ScheduledRunSource $source,
        User $actor,
    ): ScheduledJobScheduleRun {
        return DB::transaction(function () use ($schedule, $date, $outcome, $rotaTitle, $detail, $source, $actor): ScheduledJobScheduleRun {
            $run = $this->lockedRun($schedule, $date);
            if ($run?->outcome === ScheduledRunOutcome::Instantiated) {
                return $run;
            }

            $run ??= new ScheduledJobScheduleRun([
                'schedule_id' => $schedule->id,
                'run_date' => $date->toDateString(),
            ]);
            $run->fill([
                'schedule_name' => $schedule->name,
                'outcome' => $outcome,
                'rota_title' => $rotaTitle,
                'detail' => $detail === null ? null : Str::limit($detail, self::DETAIL_LIMIT - 3),
                'source' => $source,
                'created_by_user_id' => $actor->id,
            ]);
            $run->save();

            return $run;
        });
    }

    private function lockedRun(ScheduledJobSchedule $schedule, CarbonImmutable $date): ?ScheduledJobScheduleRun
    {
        return ScheduledJobScheduleRun::query()
            ->where('schedule_id', $schedule->id)
            ->whereDate('run_date', $date->toDateString())
            ->lockForUpdate()
            ->first();
    }

    /**
     * The same payload the desk would send for this job on this date.
     *
     * @param  list<string>  $areaCodes
     * @return array<string, mixed>
     */
    private function payload(ScheduledJobScheduleJob $job, CarbonImmutable $date, array $areaCodes): array
    {
        if ($job->pickup_time === null || $job->pickup_time === '') {
            throw new RuntimeException("Scheduled job {$job->id} has no pickup time.");
        }

        $sender = $this->party($job->senderParty, 'sender', $job);
        $payload = [
            'jobType' => $job->job_type->value,
            'sender' => [
                'name' => $sender->name,
                'phone' => $sender->phone,
                'organisation' => $sender->organisation,
            ],
            'collection' => $this->location(
                $this->place($job->collectionPlace, 'collection', $job),
                $job->collection_notes,
                $job->collection_blood_bike_group_id,
            ),
            'delivery' => $this->location(
                $this->place($job->deliveryPlace, 'delivery', $job),
                $job->delivery_notes,
                $job->delivery_blood_bike_group_id,
            ),
            'contents' => $job->content_label_snapshot,
            'otherContents' => $job->other_contents,
            'serviceAreas' => $areaCodes,
            'scheduledCollectionAt' => $this->collectionAt($date, (string) $job->pickup_time),
        ];

        if ($job->job_type === JobType::Milk) {
            $mother = $this->party($job->motherParty, 'mother', $job);
            $payload['milkMillilitres'] = $job->milk_millilitres;
            $payload['isBereavement'] = $job->is_bereavement;
            $payload['mother'] = [
                'name' => $mother->name,
                'phone' => $mother->phone,
                'secondaryPhone' => $mother->phone_secondary,
            ];
        } elseif ($job->milk_millilitres !== null) {
            $payload['milkMillilitres'] = $job->milk_millilitres;
        }

        return $payload;
    }

    /**
     * A London wall-clock time on the run date, as a UTC instant. A time in
     * the spring gap moves forward an hour; a time the autumn change repeats
     * takes the first (BST) occurrence, so the job is not an hour late.
     */
    private function collectionAt(CarbonImmutable $date, string $pickupTime): string
    {
        $zone = (string) config('scheduled_jobs.timezone', DeliveryJobService::SCHEDULE_ZONE);
        $wallClock = $date->toDateString().' '.substr($pickupTime, 0, 5);

        $at = CarbonImmutable::parse($wallClock, $zone)->utc();
        $hourEarlier = $at->subHour();
        if ($hourEarlier->setTimezone($zone)->format('Y-m-d H:i') === $wallClock) {
            $at = $hourEarlier;
        }

        return $at->toIso8601String();
    }

    /**
     * @return array<string, mixed>
     */
    private function location(Place $place, ?string $notes, ?string $groupId): array
    {
        $location = [
            'placeId' => $place->external_id,
            'address' => $place->address,
            'postcode' => $place->postcode,
            'latitude' => $place->latitude,
            'longitude' => $place->longitude,
            'what3words' => $place->what3words,
            'notes' => $notes,
        ];

        if ($groupId !== null) {
            $location['bloodBikeGroupId'] = $groupId;
        }

        return $location;
    }

    private function party(?Party $party, string $role, ScheduledJobScheduleJob $job): Party
    {
        return $party ?? throw new RuntimeException("Scheduled job {$job->id} has no {$role}.");
    }

    private function place(?Place $place, string $end, ScheduledJobScheduleJob $job): Place
    {
        return $place ?? throw new RuntimeException("Scheduled job {$job->id} has no {$end} place.");
    }
}
