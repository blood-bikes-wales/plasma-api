<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\JobStatus;
use App\Models\Bike;
use App\Models\DeliveryJob;
use App\Models\DeliveryLeg;
use App\Models\JobContentType;
use App\Models\OperationalShift;
use App\Models\Rider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\TestCase;

class PlannedRiderJobTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->seedServiceAreas();

        JobContentType::query()->firstOrCreate(
            ['name' => 'Blood samples'],
            ['active' => true, 'sort_order' => 1],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Milk'],
            ['active' => true, 'sort_order' => 2],
        );
    }

    public function test_a_future_standard_or_milk_job_stores_a_planned_rider_and_stays_new(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        foreach (['standard', 'milk'] as $type) {
            $at = now()->addDays(3)->startOfHour();
            $payload = $type === 'milk' ? $this->milkPayload() : $this->validPayload();

            $this->withToken('valid-token')
                ->postJson('/api/jobs', [
                    ...$payload,
                    'scheduledCollectionAt' => $at->toIso8601String(),
                    'plannedRiderId' => 200002,
                ])
                ->assertCreated()
                ->assertJsonPath('status', JobStatus::New->value)
                ->assertJsonPath('jobType', $type === 'milk' ? 'milk' : 'standard')
                ->assertJsonPath('plannedRider.id', '200002')
                ->assertJsonPath('plannedRider.name', 'Sam Rees')
                ->assertJsonPath('allocatedRider', null);
        }

        $this->assertSame(2, DeliveryLeg::query()->whereNotNull('planned_rider_id')->whereNull('operational_shift_id')->count());
    }

    public function test_a_planned_rider_is_rejected_without_a_future_collection_time(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'plannedRiderId' => 200002])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plannedRiderId']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->subHour()->toIso8601String(),
                'plannedRiderId' => 200002,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plannedRiderId']);

        $this->assertSame(0, DeliveryLeg::query()->count());
    }

    public function test_an_unknown_planned_rider_is_rejected(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->addDay()->toIso8601String(),
                'plannedRiderId' => 999999,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['plannedRiderId']);
    }

    public function test_a_job_later_today_is_allocated_when_the_planned_rider_is_already_on_shift(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $rider = Rider::factory()->create(['external_id' => 200002, 'name' => 'Sam Rees']);
        $shift = OperationalShift::factory()->create(['rider_id' => $rider->id]);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => $this->laterToday(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated()
            ->assertJsonPath('status', JobStatus::Allocated->value)
            ->assertJsonPath('plannedRider.id', '200002')
            ->assertJsonPath('allocatedRider.shiftId', $shift->id)
            ->assertJsonPath('allocatedRider.id', '200002');
    }

    public function test_a_later_day_is_not_allocated_to_a_shift_that_is_open_now(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $rider = Rider::factory()->create(['external_id' => 200002, 'name' => 'Sam Rees']);
        $shift = OperationalShift::factory()->create(['rider_id' => $rider->id]);

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->addDay()->toIso8601String(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated()
            ->assertJsonPath('status', JobStatus::New->value)
            ->assertJsonPath('allocatedRider', null);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/'.$created->json('id').'/actions/allocate', ['shiftId' => $shift->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shiftId']);

        $this->assertSame(JobStatus::New, DeliveryJob::query()->findOrFail($created->json('id'))->status);
    }

    public function test_today_allocate_only_accepts_the_planned_riders_shift(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer(), $this->otherRider()]);
        $this->mockVerifiedClaims();

        $planned = Rider::factory()->create(['external_id' => 200002, 'name' => 'Sam Rees']);
        $other = Rider::factory()->create(['external_id' => 300003, 'name' => 'Jo Morgan']);
        $otherShift = OperationalShift::factory()->create(['rider_id' => $other->id]);

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => $this->laterToday(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated()
            ->assertJsonPath('status', JobStatus::New->value);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/'.$created->json('id').'/actions/allocate', ['shiftId' => $otherShift->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shiftId']);

        $plannedShift = OperationalShift::factory()->create(['rider_id' => $planned->id]);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/'.$created->json('id').'/actions/allocate', ['shiftId' => $plannedShift->id])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Allocated->value)
            ->assertJsonPath('allocatedRider.id', '200002');
    }

    public function test_an_unplanned_same_day_job_can_still_be_allocated_to_any_active_shift(): void
    {
        $rider = Rider::factory()->create(['external_id' => 200002, 'name' => 'Sam Rees']);
        $shift = OperationalShift::factory()->create(['rider_id' => $rider->id]);
        $job = DeliveryJob::factory()->create();

        $this->fakeDirectory([$this->controller()]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$job->id}/actions/allocate", ['shiftId' => $shift->id])
            ->assertOk()
            ->assertJsonPath('status', JobStatus::Allocated->value)
            ->assertJsonPath('allocatedRider.id', '200002')
            ->assertJsonPath('plannedRider', null);
    }

    public function test_logon_allocates_todays_planned_jobs_and_leaves_later_days(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $today = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => $this->laterToday(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated()
            ->json('id');

        $later = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->addDays(4)->toIso8601String(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated()
            ->json('id');

        $bike = Bike::factory()->create(['initial_mileage' => 1000]);

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => '200002',
                'bikeId' => $bike->id,
                'startMileage' => 1000,
            ])
            ->assertCreated();

        $this->assertSame(JobStatus::Allocated, DeliveryJob::query()->findOrFail($today)->status);
        $this->assertNotNull(DeliveryJob::query()->findOrFail($today)->operational_shift_id);
        $this->assertSame(JobStatus::New, DeliveryJob::query()->findOrFail($later)->status);
        $this->assertNull(DeliveryJob::query()->findOrFail($later)->operational_shift_id);
    }

    public function test_edit_can_set_and_clear_a_planned_rider(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->addDays(2)->toIso8601String(),
            ])
            ->assertCreated();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created->json('id'), [
                'revision' => $created->json('revision'),
                'plannedRiderId' => 200002,
            ])
            ->assertOk()
            ->assertJsonPath('plannedRider.name', 'Sam Rees')
            ->assertJsonPath('status', JobStatus::New->value)
            ->assertJsonPath('allocatedRider', null);

        $reloaded = $this->withToken('valid-token')
            ->getJson('/api/jobs/'.$created->json('id'))
            ->assertOk();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created->json('id'), [
                'revision' => $reloaded->json('revision'),
                'plannedRiderId' => null,
            ])
            ->assertOk()
            ->assertJsonPath('plannedRider', null);
    }

    public function test_relay_keeps_the_planned_rider_on_the_first_leg_only(): void
    {
        $this->fakeDirectory([$this->controller(), $this->riderVolunteer()]);
        $this->mockVerifiedClaims();

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'scheduledCollectionAt' => now()->addDays(2)->toIso8601String(),
                'plannedRiderId' => 200002,
            ])
            ->assertCreated();

        $this->withToken('valid-token')
            ->postJson('/api/jobs/'.$created->json('id').'/relay', [
                'rendezvousPoints' => [[
                    'placeId' => 'ChIJRendezvous1',
                    'address' => 'Services, M4',
                    'latitude' => 51.6,
                    'longitude' => -3.4,
                    'arrivesAt' => now()->addDays(2)->addHour()->toIso8601String(),
                ]],
            ])
            ->assertOk()
            ->assertJsonPath('legs.0.plannedRider.id', '200002')
            ->assertJsonPath('legs.1.plannedRider', null);
    }

    /**
     * A collection time that is still today in London and still in the future.
     * A fixed hour offset crosses midnight when CI runs in the evening, and the
     * API then treats the job as a later day.
     */
    private function laterToday(): string
    {
        $now = now()->copy()->timezone('Europe/London');
        $later = $now->copy()->addHours(2);

        if ($later->toDateString() !== $now->toDateString()) {
            $later = $now->copy()->endOfDay();
        }

        return $later->toIso8601String();
    }

    /**
     * @param  list<array<string, mixed>>  $volunteers
     */
    private function fakeDirectory(array $volunteers): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => $volunteers]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function controller(): array
    {
        return $this->volunteer(100001, 'Alex Morgan', 'Controller', 'rider@bloodbikes.wales');
    }

    /**
     * @return array<string, mixed>
     */
    private function riderVolunteer(): array
    {
        return $this->volunteer(200002, 'Sam Rees', 'Rider - East', 'sam@bloodbikes.wales');
    }

    /**
     * @return array<string, mixed>
     */
    private function otherRider(): array
    {
        return $this->volunteer(300003, 'Jo Morgan', 'Rider', 'jo@bloodbikes.wales');
    }

    /**
     * @return array<string, mixed>
     */
    private function volunteer(int $id, string $name, string $roleName, string $email): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'roles' => [
                ['role' => ['id' => 5001, 'name' => $roleName]],
            ],
            'volunteer_properties' => [
                ['volunteer_property' => ['name' => 'Email', 'value' => $email]],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'sender' => [
                'name' => 'Dr Patel',
                'phone' => '029 2074 7747',
                'organisation' => 'University Hospital of Wales',
            ],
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
            'contents' => 'Blood samples',
            'serviceAreas' => ['E'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function milkPayload(): array
    {
        return [
            ...$this->validPayload(),
            'jobType' => 'milk',
            'contents' => 'Milk',
            'milkMillilitres' => 2500,
            'mother' => [
                'name' => 'Megan Evans',
                'phone' => '07700 900101',
            ],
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
