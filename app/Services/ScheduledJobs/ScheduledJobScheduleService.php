<?php

namespace App\Services\ScheduledJobs;

use App\Enums\JobType;
use App\Enums\Weekday;
use App\Models\JobContentType;
use App\Models\Party;
use App\Models\Place;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleDay;
use App\Models\ScheduledJobScheduleJob;
use App\Models\ServiceArea;
use App\Models\User;
use App\Support\MilkContents;
use App\Support\OtherContents;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * CRUD for recurring run templates (PLM-46). A schedule and its fixed jobs
 * are saved together as one unit; nothing here is allocatable or ever
 * touches delivery_requests/delivery_legs. PLM-47/48 turn a fixed job into a
 * live job on a matching day.
 */
final class ScheduledJobScheduleService
{
    private const array RELATIONS = [
        'days',
        'serviceAreas',
        'jobs.senderParty',
        'jobs.motherParty',
        'jobs.collectionPlace',
        'jobs.deliveryPlace',
        'jobs.collectionBloodBikeGroup',
        'jobs.deliveryBloodBikeGroup',
        'jobs.contentType',
    ];

    /**
     * @return Collection<int, ScheduledJobSchedule>
     */
    public function list(): Collection
    {
        return ScheduledJobSchedule::query()
            ->with(self::RELATIONS)
            ->orderByRaw('LOWER(name)')
            ->orderBy('id')
            ->get();
    }

    public function find(string $id): ScheduledJobSchedule
    {
        return ScheduledJobSchedule::query()->with(self::RELATIONS)->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(User $actor, array $payload): ScheduledJobSchedule
    {
        return DB::transaction(function () use ($actor, $payload): ScheduledJobSchedule {
            $schedule = ScheduledJobSchedule::query()->create([
                'name' => $payload['name'],
                'runs_bank_holidays' => (bool) ($payload['runsBankHolidays'] ?? false),
                'runs_on_date' => $payload['runsOnDate'] ?? null,
                'rota_title' => $payload['rotaTitle'] ?? null,
                'active' => array_key_exists('active', $payload) ? (bool) $payload['active'] : true,
                'created_by_user_id' => $actor->id,
            ]);

            $this->syncDays($schedule, $payload['runsDays'] ?? []);
            $schedule->serviceAreas()->sync($this->serviceAreaIds($payload['serviceAreas']));
            $this->syncJobs($schedule, $payload['jobs']);

            Log::info('Recurring run template created.', [
                'scheduled_job_schedule_id' => $schedule->id,
                'name' => $schedule->name,
                'user_id' => $actor->id,
            ]);

            return $this->find($schedule->id);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(User $actor, ScheduledJobSchedule $schedule, array $payload): ScheduledJobSchedule
    {
        return DB::transaction(function () use ($actor, $schedule, $payload): ScheduledJobSchedule {
            $changes = [];
            foreach ([
                'name' => 'name',
                'runsBankHolidays' => 'runs_bank_holidays',
                'runsOnDate' => 'runs_on_date',
                'rotaTitle' => 'rota_title',
                'active' => 'active',
            ] as $key => $column) {
                if (array_key_exists($key, $payload)) {
                    $changes[$column] = $payload[$key];
                }
            }

            if ($changes !== []) {
                $schedule->update($changes);
            }

            if (array_key_exists('runsDays', $payload)) {
                $this->syncDays($schedule, $payload['runsDays'] ?? []);
            }

            if (array_key_exists('serviceAreas', $payload)) {
                $schedule->serviceAreas()->sync($this->serviceAreaIds($payload['serviceAreas']));
            }

            if (array_key_exists('jobs', $payload)) {
                $schedule->jobs()->delete();
                $this->syncJobs($schedule, $payload['jobs']);
            }

            Log::info('Recurring run template updated.', [
                'scheduled_job_schedule_id' => $schedule->id,
                'name' => $schedule->name,
                'active' => $schedule->active,
                'user_id' => $actor->id,
            ]);

            return $this->find($schedule->id);
        });
    }

    public function delete(User $actor, ScheduledJobSchedule $schedule): void
    {
        Log::info('Recurring run template deleted.', [
            'scheduled_job_schedule_id' => $schedule->id,
            'name' => $schedule->name,
            'user_id' => $actor->id,
        ]);

        $schedule->delete();
    }

    /**
     * Replace the schedule's weekday rows with the given slug list.
     *
     * @param  list<string>|mixed  $daySlugs
     */
    private function syncDays(ScheduledJobSchedule $schedule, mixed $daySlugs): void
    {
        $schedule->days()->delete();

        if (! is_array($daySlugs)) {
            return;
        }

        $seen = [];
        foreach ($daySlugs as $slug) {
            if (! is_string($slug)) {
                continue;
            }

            $weekday = Weekday::tryFromSlug($slug);
            if ($weekday === null) {
                continue;
            }

            if (isset($seen[$weekday->value])) {
                continue;
            }
            $seen[$weekday->value] = true;

            ScheduledJobScheduleDay::query()->create([
                'scheduled_job_schedule_id' => $schedule->id,
                'day_of_week' => $weekday,
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     */
    private function syncJobs(ScheduledJobSchedule $schedule, array $jobs): void
    {
        foreach (array_values($jobs) as $index => $job) {
            $this->createJob($schedule, $job, $index + 1);
        }
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function createJob(ScheduledJobSchedule $schedule, array $job, int $position): ScheduledJobScheduleJob
    {
        $jobType = JobType::tryFrom((string) ($job['jobType'] ?? '')) ?? JobType::Standard;
        $sender = $job['sender'];
        $collection = $job['collection'];
        $delivery = $job['delivery'];

        $senderParty = Party::query()->create([
            'name' => $sender['name'],
            'phone' => $sender['phone'],
            'organisation' => $sender['organisation'] ?? null,
        ]);

        $contents = (string) $job['contents'];
        $motherPartyId = null;
        $milkMillilitres = null;
        $isBereavement = false;
        if ($jobType === JobType::Milk) {
            $mother = $job['mother'] ?? [];
            $motherParty = Party::query()->create([
                'name' => $mother['name'] ?? 'Unknown',
                'phone' => $mother['phone'] ?? '',
                'phone_secondary' => $mother['secondaryPhone'] ?? null,
            ]);
            $motherPartyId = $motherParty->id;
            $milkMillilitres = $job['milkMillilitres'];
            $isBereavement = filter_var($job['isBereavement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        } elseif (MilkContents::isMilkName($contents)) {
            $milkMillilitres = $job['milkMillilitres'] ?? null;
        }

        $collectionPlace = $this->upsertPlace($collection);
        $deliveryPlace = $this->upsertPlace($delivery);

        $otherContents = OtherContents::isOtherName($contents)
            ? OtherContents::normalise($job['otherContents'] ?? null)
            : null;
        $contentTypeId = JobContentType::query()->where('name', $contents)->value('id');

        return ScheduledJobScheduleJob::query()->create([
            'schedule_id' => $schedule->id,
            'position' => $position,
            'job_type' => $jobType,
            'pickup_time' => $job['pickupTime'] ?? null,
            'sender_party_id' => $senderParty->id,
            'mother_party_id' => $motherPartyId,
            'milk_millilitres' => $milkMillilitres,
            'is_bereavement' => $isBereavement,
            'collection_place_id' => $collectionPlace->id,
            'delivery_place_id' => $deliveryPlace->id,
            'collection_notes' => $collection['notes'] ?? null,
            'delivery_notes' => $delivery['notes'] ?? null,
            'collection_blood_bike_group_id' => $collection['bloodBikeGroupId'] ?? null,
            'delivery_blood_bike_group_id' => $delivery['bloodBikeGroupId'] ?? null,
            'content_type_id' => $contentTypeId,
            'content_label_snapshot' => $contents,
            'other_contents' => $otherContents,
        ]);
    }

    /**
     * @param  array<string>  $location
     */
    private function upsertPlace(array $location): Place
    {
        $place = Place::query()->where('external_id', $location['placeId'])->first();

        if ($place === null) {
            return Place::query()->create([
                'external_id' => $location['placeId'],
                'address' => $location['address'],
                'postcode' => $location['postcode'] ?? null,
                'latitude' => $location['latitude'],
                'longitude' => $location['longitude'],
                'what3words' => $location['what3words'] ?? null,
            ]);
        }

        $place->fill([
            'address' => $location['address'],
            'latitude' => $location['latitude'],
            'longitude' => $location['longitude'],
            'what3words' => $location['what3words'] ?? null,
        ]);
        $place->save();

        return $place;
    }

    /**
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function serviceAreaIds(array $codes): array
    {
        $normalized = array_map(static fn (string $code): string => strtoupper($code), $codes);

        return ServiceArea::query()->whereIn('code', $normalized)->pluck('id')->all();
    }
}
