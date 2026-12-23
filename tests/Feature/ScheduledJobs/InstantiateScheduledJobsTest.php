<?php

namespace Tests\Feature\ScheduledJobs;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\JobStatus;
use App\Enums\ScheduledRunOutcome;
use App\Enums\ScheduledRunSource;
use App\Enums\Weekday;
use App\Models\Bike;
use App\Models\BloodBikeGroup;
use App\Models\DeliveryLeg;
use App\Models\DeliveryRequest;
use App\Models\JobContentType;
use App\Models\OperationalShift;
use App\Models\Party;
use App\Models\Place;
use App\Models\Rider;
use App\Models\ScheduledJobSchedule;
use App\Models\ScheduledJobScheduleDay;
use App\Models\ScheduledJobScheduleJob;
use App\Models\ScheduledJobScheduleRun;
use App\Models\ScheduledJobScheduleRunRequest;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\ScheduledJobs\ScheduledRunAlreadyInstantiatedException;
use App\Services\ScheduledJobs\ScheduledRunInstantiator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\TestCase;

class InstantiateScheduledJobsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;

    private const int RIDER = 200002;

    private const int OTHER_RIDER = 300003;

    /**
     * @var list<array<string, mixed>>
     */
    private array $shifts = [];

    private bool $shiftsFail = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 14 December 2026, 00:01 in London (GMT).
        CarbonImmutable::setTestNow('2026-12-14 00:01:00');

        config()->set('services.three_rings', [
            'base_url' => 'https://www.3r.org.uk',
            'key' => 'test-key',
            'contact_email' => 'dev@bloodbikes.wales',
            'rate_limit' => ['max_attempts' => 15, 'decay_seconds' => 60],
            'cache' => [
                'volunteers' => ['fresh' => 3600, 'stale' => 86400],
                'roles' => ['fresh' => 21600, 'stale' => 172800],
                'shifts' => ['fresh' => 300, 'stale' => 3600],
            ],
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'www.3r.org.uk/directory.json*' => fn () => Http::response(['volunteers' => [
                $this->volunteer(100001, 'Alex Morgan', 'Controller', 'rider@bloodbikes.wales'),
                $this->volunteer(self::RIDER, 'Sam Rees', 'Rider - East', 'sam@bloodbikes.wales'),
                $this->volunteer(self::OTHER_RIDER, 'Jo Morgan', 'Rider - East', 'jo@bloodbikes.wales'),
            ]]),
            'www.3r.org.uk/shift.json*' => fn () => $this->shiftsFail
                ? Http::response('boom', 500)
                : Http::response(['shifts' => $this->shifts]),
        ]);

        $this->seedServiceAreas();
        foreach (['Samples - Bloods', 'Milk', 'Other'] as $index => $name) {
            JobContentType::query()->firstOrCreate(['name' => $name], ['active' => true, 'sort_order' => $index + 1]);
        }
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_the_rostered_rider_is_assigned_the_days_jobs(): void
    {
        $schedule = $this->schedule(jobs: [
            ['pickup_time' => '09:00:00'],
            ['pickup_time' => '13:30:00'],
        ]);
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')
            ->expectsOutputToContain('instantiated')
            ->assertExitCode(0);

        $system = User::query()->where('email', 'plasma-system@system.invalid')->firstOrFail();
        $this->assertNull($system->google_id);
        $this->assertFalse((bool) $system->is_admin);

        $requests = DeliveryRequest::query()->orderBy('scheduled_collection_at')->get();
        $this->assertCount(2, $requests);
        $this->assertSame(
            ['2026-12-14T09:00:00+00:00', '2026-12-14T13:30:00+00:00'],
            $requests->map(fn (DeliveryRequest $request): string => $request->scheduled_collection_at->toIso8601String())->all(),
        );
        foreach ($requests as $request) {
            $this->assertSame($system->id, $request->created_by_user_id);
            $this->assertSame(JobStatus::New, $request->status);
            $this->assertSame(['E'], $request->serviceAreas->pluck('code')->all());
        }

        $rider = Rider::query()->where('external_id', self::RIDER)->firstOrFail();
        $this->assertSame(2, DeliveryLeg::query()->where('planned_rider_id', $rider->id)->whereNull('operational_shift_id')->count());

        $run = ScheduledJobScheduleRun::query()->sole();
        $this->assertSame($schedule->id, $run->schedule_id);
        $this->assertSame('2026-12-14', $run->run_date->toDateString());
        $this->assertSame(ScheduledRunOutcome::Instantiated, $run->outcome);
        $this->assertSame(ScheduledRunSource::System, $run->source);
        $this->assertSame('Cardiff Run', $run->rota_title);
        $this->assertSame([1, 2], $run->requests->pluck('position')->all());

        $this->mockVerifiedClaims();
        $jobs = $this->withToken('valid-token')
            ->getJson('/api/jobs/active')
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $jobs);
        foreach ($jobs as $job) {
            $this->assertSame([
                'runDate' => '2026-12-14',
                'scheduleName' => 'Cardiff samples run',
                'rotaTitle' => 'Cardiff Run',
            ], $job['scheduledRun']);
            $this->assertSame((string) self::RIDER, $job['plannedRider']['id']);
        }
    }

    public function test_a_rider_already_on_shift_is_allocated_straight_away(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);
        $rider = Rider::factory()->create(['external_id' => self::RIDER, 'name' => 'Sam Rees']);
        $shift = OperationalShift::factory()->create(['rider_id' => $rider->id]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $leg = DeliveryLeg::query()->sole();
        $this->assertSame(JobStatus::Allocated, $leg->status);
        $this->assertSame($shift->id, $leg->operational_shift_id);
    }

    public function test_logging_on_later_binds_the_assigned_jobs(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);
        $this->assertSame(JobStatus::New, DeliveryLeg::query()->sole()->status);

        $bike = Bike::factory()->create(['initial_mileage' => 1000]);

        $this->mockVerifiedClaims();
        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::RIDER,
                'bikeId' => $bike->id,
                'startMileage' => 1000,
            ])
            ->assertCreated();

        $leg = DeliveryLeg::query()->sole();
        $this->assertSame(JobStatus::Allocated, $leg->status);
        $this->assertNotNull($leg->operational_shift_id);
    }

    public function test_nobody_on_the_rota_creates_nothing(): void
    {
        $this->schedule();
        $this->rostered('Swansea Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $this->assertSame(0, DeliveryRequest::query()->count());
        $run = ScheduledJobScheduleRun::query()->sole();
        $this->assertSame(ScheduledRunOutcome::SkippedNoRider, $run->outcome);
        $this->assertSame('Cardiff Run', $run->rota_title);
        $this->assertSame(0, ScheduledJobScheduleRunRequest::query()->count());
    }

    public function test_a_schedule_without_a_rota_name_is_skipped_without_asking_three_rings(): void
    {
        $this->schedule(['rota_title' => '   ']);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $this->assertSame(ScheduledRunOutcome::SkippedNoRotaTitle, ScheduledJobScheduleRun::query()->sole()->outcome);
        $this->assertSame(0, DeliveryRequest::query()->count());
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/shift.json'));
    }

    public function test_more_than_one_rider_on_the_rota_is_left_for_the_desk(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);
        $this->rostered('Cardiff Run', [self::OTHER_RIDER], '2026-12-14T13:00:00Z');

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $run = ScheduledJobScheduleRun::query()->sole();
        $this->assertSame(ScheduledRunOutcome::SkippedMultipleRiders, $run->outcome);
        $this->assertStringContainsString(self::RIDER.', '.self::OTHER_RIDER, (string) $run->detail);
        $this->assertSame(0, DeliveryRequest::query()->count());
    }

    public function test_the_rota_name_ignores_case_and_extra_spaces(): void
    {
        $this->schedule(['rota_title' => '  cardiff   RUN ']);
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $run = ScheduledJobScheduleRun::query()->sole();
        $this->assertSame(ScheduledRunOutcome::Instantiated, $run->outcome);
        $this->assertSame('Cardiff Run', $run->rota_title);
    }

    public function test_the_shift_title_is_used_when_configured(): void
    {
        config()->set('services.three_rings.shift_type_source', 'title');
        $this->schedule();
        $this->rostered('Somewhere else', [self::RIDER], title: 'Cardiff Run');

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $this->assertSame(ScheduledRunOutcome::Instantiated, ScheduledJobScheduleRun::query()->sole()->outcome);
    }

    public function test_last_nights_shift_does_not_count_for_today(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER], '2026-12-13T19:00:00Z');

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $this->assertSame(ScheduledRunOutcome::SkippedNoRider, ScheduledJobScheduleRun::query()->sole()->outcome);
    }

    public function test_a_three_rings_failure_is_recorded_and_fails_the_command(): void
    {
        $this->schedule();
        $this->schedule(['name' => 'No rota run', 'rota_title' => null]);
        $this->shiftsFail = true;

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(1);

        $runs = ScheduledJobScheduleRun::query()->get()->keyBy('schedule_name');
        $this->assertSame(ScheduledRunOutcome::Failed, $runs['Cardiff samples run']->outcome);
        $this->assertStringContainsString('Three Rings shifts were unavailable', (string) $runs['Cardiff samples run']->detail);
        $this->assertSame(ScheduledRunOutcome::SkippedNoRotaTitle, $runs['No rota run']->outcome);
        $this->assertSame(0, DeliveryRequest::query()->count());
    }

    public function test_a_rostered_volunteer_missing_from_the_directory_fails_the_run(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [999999]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(1);

        $run = ScheduledJobScheduleRun::query()->sole();
        $this->assertSame(ScheduledRunOutcome::Failed, $run->outcome);
        $this->assertStringContainsString('Volunteer 999999', (string) $run->detail);
    }

    public function test_a_second_run_for_the_same_date_does_nothing(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);
        $this->artisan('scheduled-jobs:instantiate')
            ->expectsOutputToContain('already processed')
            ->assertExitCode(0);
        $this->artisan('scheduled-jobs:instantiate', ['--retry' => true])->assertExitCode(0);

        $this->assertSame(1, DeliveryRequest::query()->count());
        $this->assertSame(1, ScheduledJobScheduleRun::query()->count());
    }

    public function test_an_instantiated_run_cannot_be_instantiated_again(): void
    {
        $schedule = $this->schedule();
        ScheduledJobScheduleRun::factory()->forSchedule($schedule)->create([
            'run_date' => '2026-12-14',
            'outcome' => ScheduledRunOutcome::Instantiated,
        ]);
        $rider = Rider::factory()->create(['external_id' => self::RIDER]);

        $this->expectException(ScheduledRunAlreadyInstantiatedException::class);

        try {
            $this->app->make(ScheduledRunInstantiator::class)->instantiate(
                $schedule,
                CarbonImmutable::parse('2026-12-14', 'Europe/London'),
                $rider,
                'Cardiff Run',
                ScheduledRunSource::Controller,
                User::factory()->create(),
            );
        } finally {
            $this->assertSame(0, DeliveryRequest::query()->count());
        }
    }

    public function test_one_bad_job_rolls_back_the_whole_schedule(): void
    {
        $retired = BloodBikeGroup::factory()->inactive()->create();
        $this->schedule(jobs: [
            [],
            ['collection_blood_bike_group_id' => $retired->id],
        ]);
        $this->rostered('Cardiff Run', [self::RIDER]);
        $parties = Party::query()->count();

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(1);

        $this->assertSame(0, DeliveryRequest::query()->count());
        $this->assertSame(0, DeliveryLeg::query()->count());
        $this->assertSame($parties, Party::query()->count());
        $this->assertSame(0, ScheduledJobScheduleRunRequest::query()->count());
        $this->assertSame(ScheduledRunOutcome::Failed, ScheduledJobScheduleRun::query()->sole()->outcome);
    }

    public function test_retry_reattempts_a_skipped_run(): void
    {
        $this->schedule();

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);
        $this->assertSame(ScheduledRunOutcome::SkippedNoRider, ScheduledJobScheduleRun::query()->sole()->outcome);

        $this->rostered('Cardiff Run', [self::RIDER]);
        $this->app['cache']->flush();

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);
        $this->assertSame(0, DeliveryRequest::query()->count());

        $this->artisan('scheduled-jobs:instantiate', ['--retry' => true])->assertExitCode(0);
        $this->assertSame(1, DeliveryRequest::query()->count());
        $this->assertSame(ScheduledRunOutcome::Instantiated, ScheduledJobScheduleRun::query()->sole()->outcome);
    }

    public function test_desk_created_jobs_are_left_alone(): void
    {
        $existing = DeliveryRequest::factory()->create();
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $this->assertSame(2, DeliveryRequest::query()->count());
        $this->assertNull(ScheduledJobScheduleRunRequest::query()->find($existing->id));
    }

    public function test_a_pickup_in_the_spring_gap_moves_forward_an_hour(): void
    {
        $this->schedule(jobs: [['pickup_time' => '01:30:00']], days: [Weekday::Sunday]);
        $this->rostered('Cardiff Run', [self::RIDER], '2027-03-28T08:00:00Z');

        $this->artisan('scheduled-jobs:instantiate', ['--date' => '2027-03-28'])->assertExitCode(0);

        $this->assertSame(
            '2027-03-28T01:30:00+00:00',
            DeliveryRequest::query()->sole()->scheduled_collection_at->toIso8601String(),
        );
    }

    public function test_a_pickup_in_the_autumn_repeat_takes_the_first_one(): void
    {
        $this->schedule(jobs: [['pickup_time' => '01:30:00']], days: [Weekday::Sunday]);
        $this->rostered('Cardiff Run', [self::RIDER], '2026-10-25T08:00:00Z');

        $this->artisan('scheduled-jobs:instantiate', ['--date' => '2026-10-25'])->assertExitCode(0);

        $this->assertSame(
            '2026-10-25T00:30:00+00:00',
            DeliveryRequest::query()->sole()->scheduled_collection_at->toIso8601String(),
        );
    }

    public function test_template_details_are_copied_onto_fresh_records(): void
    {
        $group = BloodBikeGroup::factory()->create(['name' => 'Severn Freewheelers']);
        $schedule = $this->schedule(jobs: [
            [
                'content_label_snapshot' => 'Other',
                'other_contents' => 'Cool box',
                'collection_notes' => 'Ring the bell',
                'delivery_blood_bike_group_id' => $group->id,
            ],
        ]);
        ScheduledJobScheduleJob::factory()->milk()->create([
            'schedule_id' => $schedule->id,
            'position' => 2,
            'pickup_time' => '10:00:00',
            'is_bereavement' => true,
        ]);
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $templates = ScheduledJobScheduleJob::query()->orderBy('position')->get();
        $run = ScheduledJobScheduleRun::query()->sole();
        /** @var DeliveryRequest $standard */
        $standard = DeliveryRequest::query()->findOrFail($run->requests[0]->delivery_request_id);
        /** @var DeliveryRequest $milk */
        $milk = DeliveryRequest::query()->findOrFail($run->requests[1]->delivery_request_id);

        $this->assertSame('Other', $standard->content_label_snapshot);
        $this->assertSame('Cool box', $standard->other_contents);
        $this->assertNotSame($templates[0]->sender_party_id, $standard->sender_party_id);
        $this->assertSame($templates[0]->senderParty->name, $standard->senderParty->name);
        $this->assertSame('Ring the bell', $standard->legs->sole()->collection_notes);
        $this->assertSame($templates[0]->collection_place_id, $standard->legs->sole()->collection_place_id);
        $this->assertDatabaseHas('delivery_request_blood_bike_group_handoffs', [
            'delivery_request_id' => $standard->id,
            'blood_bike_group_id' => $group->id,
            'name_snapshot' => 'Severn Freewheelers',
        ]);

        $this->assertSame('milk', $milk->job_type->value);
        $this->assertTrue($milk->is_bereavement);
        $this->assertSame(2500, $milk->milkDetail->milk_millilitres);
        $this->assertNotSame($templates[1]->mother_party_id, $milk->milkDetail->mother_party_id);
        $this->assertSame($templates[1]->motherParty->name, $milk->milkDetail->motherParty->name);
    }

    public function test_map_picked_locations_keep_their_words_on_created_jobs(): void
    {
        $collection = Place::factory()->what3words()->create([
            'address' => 'Near the farm gate',
            'latitude' => 51.520850,
            'longitude' => -3.195520,
        ]);
        $delivery = Place::factory()->what3words('index.home.raft')->create([
            'address' => 'Hospital bay',
            'latitude' => 51.5068,
            'longitude' => -3.19,
        ]);
        $this->schedule(jobs: [[
            'collection_place_id' => $collection->id,
            'delivery_place_id' => $delivery->id,
        ]]);
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);

        $leg = DeliveryLeg::query()->sole();
        $this->assertSame('filled.count.soap', $leg->collectionPlace->what3words);
        $this->assertSame('w3w:filled.count.soap', $leg->collectionPlace->external_id);
        $this->assertSame('index.home.raft', $leg->deliveryPlace->what3words);
        $this->assertSame('w3w:index.home.raft', $leg->deliveryPlace->external_id);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER]);

        $this->artisan('scheduled-jobs:instantiate', ['--dry-run' => true])
            ->expectsOutputToContain('would be instantiated')
            ->assertExitCode(0);

        $this->assertSame(0, ScheduledJobScheduleRun::query()->count());
        $this->assertSame(0, DeliveryRequest::query()->count());
        $this->assertSame(0, Rider::query()->count());
        $this->assertSame(0, User::query()->where('email', 'plasma-system@system.invalid')->count());
    }

    public function test_the_date_option_runs_another_day(): void
    {
        $this->schedule();
        $this->rostered('Cardiff Run', [self::RIDER], '2026-12-15T08:00:00Z');

        // Tuesday is not in a Monday-only schedule.
        $this->artisan('scheduled-jobs:instantiate', ['--date' => '2026-12-15'])
            ->expectsOutputToContain('No schedules run on this date.')
            ->assertExitCode(0);

        $this->artisan('scheduled-jobs:instantiate', ['--date' => '15/12/2026'])->assertExitCode(2);
        $this->assertSame(0, ScheduledJobScheduleRun::query()->count());
    }

    public function test_an_uncovered_year_fails_closed(): void
    {
        $this->schedule();

        $this->artisan('scheduled-jobs:instantiate', ['--date' => '2031-01-06'])->assertExitCode(1);

        $this->assertSame(0, ScheduledJobScheduleRun::query()->count());
    }

    public function test_a_scheduled_job_stays_editable_after_its_pickup_time(): void
    {
        $this->schedule(jobs: [['pickup_time' => '00:00:00']]);
        $this->rostered('Cardiff Run', [self::RIDER]);
        $this->artisan('scheduled-jobs:instantiate')->assertExitCode(0);
        $id = DeliveryLeg::query()->sole()->id;

        $this->mockVerifiedClaims();
        $shown = $this->withToken('valid-token')->getJson('/api/jobs/'.$id)->assertOk();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$id, [
                'revision' => $shown->json('revision'),
                'plannedRiderId' => self::RIDER,
            ])
            ->assertOk()
            ->assertJsonPath('scheduledRun.rotaTitle', 'Cardiff Run');
    }

    public function test_a_desk_planned_job_is_still_locked_after_its_pickup_time(): void
    {
        $this->mockVerifiedClaims();
        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->deskPayload(),
                'scheduledCollectionAt' => '2026-12-14T09:00:00Z',
                'plannedRiderId' => self::RIDER,
            ])
            ->assertCreated()
            ->assertJsonPath('scheduledRun', null);

        CarbonImmutable::setTestNow('2026-12-14 10:00:00');

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created->json('id'), [
                'revision' => $created->json('revision'),
                'plannedRiderId' => self::RIDER,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plannedRiderId']);
    }

    /**
     * A Monday schedule on the "Cardiff Run" rota in area E.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $jobs
     * @param  list<Weekday>  $days
     */
    private function schedule(array $attributes = [], array $jobs = [[]], array $days = [Weekday::Monday]): ScheduledJobSchedule
    {
        $schedule = ScheduledJobSchedule::factory()->create([
            'name' => 'Cardiff samples run',
            'rota_title' => 'Cardiff Run',
            ...$attributes,
        ]);
        $schedule->days()->delete();
        foreach ($days as $day) {
            ScheduledJobScheduleDay::query()->create([
                'scheduled_job_schedule_id' => $schedule->id,
                'day_of_week' => $day,
            ]);
        }
        $schedule->serviceAreas()->sync([ServiceArea::query()->where('code', 'E')->value('id')]);

        foreach ($jobs as $index => $job) {
            ScheduledJobScheduleJob::factory()->create([
                'schedule_id' => $schedule->id,
                'position' => $index + 1,
                ...$job,
            ]);
        }

        return $schedule;
    }

    /**
     * @param  list<int>  $volunteerIds
     */
    private function rostered(string $rota, array $volunteerIds, string $start = '2026-12-14T08:00:00Z', string $title = 'Day'): void
    {
        $id = count($this->shifts) + 1;
        $this->shifts[] = [
            'id' => $id,
            'title' => $title,
            'start_datetime' => $start,
            'duration' => 43200,
            'rota' => ['id' => 7000 + $id, 'name' => $rota],
            'volunteer_shifts' => array_map(
                static fn (int $volunteerId): array => ['id' => $volunteerId, 'volunteer' => ['id' => $volunteerId, 'name' => 'Someone']],
                $volunteerIds,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function volunteer(int $id, string $name, string $roleName, string $email): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'roles' => [['role' => ['id' => 5001, 'name' => $roleName]]],
            'volunteer_properties' => [
                ['volunteer_property' => ['name' => 'Email', 'value' => $email]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function deskPayload(): array
    {
        return [
            'sender' => ['name' => 'Dr Patel', 'phone' => '029 2074 7747'],
            'collection' => [
                'placeId' => 'ChIJCollectionPlaceId0001',
                'address' => 'University Hospital of Wales, Cardiff CF14 4XW',
                'latitude' => 51.5068,
                'longitude' => -3.19,
            ],
            'delivery' => [
                'placeId' => 'ChIJDeliveryPlaceId0001',
                'address' => 'Royal Glamorgan Hospital, Llantrisant CF72 8XR',
                'latitude' => 51.547,
                'longitude' => -3.391,
            ],
            'contents' => 'Samples - Bloods',
            'serviceAreas' => ['E'],
        ];
    }

    private function mockVerifiedClaims(): void
    {
        $this->mock(GoogleIdTokenVerifier::class, function ($mock): void {
            $mock->shouldReceive('verify')
                ->with('valid-token')
                ->andReturn([
                    'sub' => 'google-sub-123',
                    'email' => 'rider@bloodbikes.wales',
                    'email_verified' => true,
                    'hd' => 'bloodbikes.wales',
                    'name' => 'Test User',
                ]);
        });
    }
}
