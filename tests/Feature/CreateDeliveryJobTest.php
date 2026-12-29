<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\JobStatus;
use App\Enums\JobType;
use App\Models\DeliveryJob;
use App\Models\JobContentType;
use App\Models\OperationalShift;
use App\Models\Place;
use App\Models\User;
use App\Rules\UkPhoneNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsServiceAreas;
use Tests\TestCase;

class CreateDeliveryJobTest extends TestCase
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
        JobContentType::query()->firstOrCreate(
            ['name' => 'Samples - Bloods'],
            ['active' => true, 'sort_order' => 3],
        );
    }

    public function test_unauthenticated_requests_are_denied(): void
    {
        $this->postJson('/api/jobs', [])->assertUnauthorized();
    }

    public function test_a_rider_cannot_create_a_job(): void
    {
        $this->fakeDirectory($this->volunteer('Rider'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertForbidden();
    }

    public function test_a_controller_creates_a_job_in_the_new_state(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $response = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('status', JobStatus::New->value)
            ->assertJsonPath('reference', 'JB-0001')
            ->assertJsonPath('sender.name', 'Dr Patel')
            ->assertJsonPath('sender.phone', '02920747747')
            ->assertJsonPath('sender.organisation', 'University Hospital of Wales')
            ->assertJsonPath('collection.placeId', 'ChIJCollectionPlaceId0001')
            ->assertJsonPath('collection.address', 'University Hospital of Wales, Cardiff CF14 4XW')
            ->assertJsonPath('collection.latitude', 51.5068)
            ->assertJsonPath('delivery.placeId', 'ChIJDeliveryPlaceId0001')
            ->assertJsonPath('contents', 'Blood samples')
            ->assertJsonPath('serviceAreas', ['E'])
            ->assertJsonMissingPath('data');

        $this->assertDatabaseHas('places', [
            'external_id' => 'ChIJCollectionPlaceId0001',
        ]);
        $this->assertDatabaseHas('delivery_legs', [
            'reference' => 'JB-0001',
            'status' => JobStatus::New->value,
        ]);
        $this->assertDatabaseHas('parties', [
            'name' => 'Dr Patel',
        ]);
        $this->assertSame(1, DeliveryJob::query()->count());
    }

    public function test_contents_must_be_an_active_list_entry(): void
    {
        JobContentType::factory()->inactive()->create(['name' => 'Retired thing']);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        foreach (['Free text the old form allowed', 'Retired thing', 'blood samples'] as $contents) {
            $this->withToken('valid-token')
                ->postJson('/api/jobs', [...$this->validPayload(), 'contents' => $contents])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['contents']);
        }

        $this->withToken('valid-token')
            ->postJson('/api/jobs', array_diff_key($this->validPayload(), ['contents' => true]))
            ->assertUnprocessable()
            ->assertJsonPath('errors.contents.0', 'Choose the contents.');

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_deactivated_or_renamed_entry_does_not_change_existing_jobs_or_relay_legs(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $jobId = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->json('id');

        JobContentType::query()->where('name', 'Blood samples')->update(['active' => false]);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contents']);

        // The old job still shows the text it was created with, and relaying it still copies it to the legs.
        $this->withToken('valid-token')
            ->getJson('/api/jobs/active')
            ->assertOk()
            ->assertJsonPath('data.0.contents', 'Blood samples');

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$jobId}/relay", [
                'rendezvousPoints' => [[
                    'placeId' => 'ChIJRendezvous0001',
                    'address' => 'Services, Pont Abraham SA4 0FU',
                    'latitude' => 51.76,
                    'longitude' => -4.09,
                    'arrivesAt' => '2026-11-20T10:15:00+00:00',
                ]],
            ])
            ->assertOk();

        $this->assertSame(
            ['Blood samples', 'Blood samples'],
            DeliveryJob::query()->with('request')->orderBy('leg_number')->get()->pluck('contents')->all(),
        );
    }

    public function test_an_admin_can_create_a_job_without_a_controller_role(): void
    {
        User::factory()->admin()->create([
            'email' => 'rider@bloodbikes.wales',
            'google_id' => null,
        ]);

        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => []]),
        ]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('status', JobStatus::New->value);
    }

    public function test_omitting_job_type_creates_a_standard_job(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('jobType', 'standard')
            ->assertJsonPath('milkMillilitres', null);

        $this->assertDatabaseHas('delivery_requests', [
            'reference' => 'JB-0001',
            'job_type' => 'standard',
        ]);
        $this->assertDatabaseMissing('milk_job_details', [
            'delivery_request_id' => DeliveryJob::query()->where('reference', 'JB-0001')->value('request_id'),
        ]);
    }

    public function test_a_blank_job_type_is_treated_as_standard(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => '', 'milkMillilitres' => null])
            ->assertCreated()
            ->assertJsonPath('jobType', 'standard')
            ->assertJsonPath('milkMillilitres', null);
    }

    public function test_a_milk_job_stores_and_returns_millilitres(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertCreated()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('milkMillilitres', 2500);

        $job = DeliveryJob::query()->where('reference', 'JB-0001')->firstOrFail();
        $this->assertSame(JobType::Milk, $job->job_type);
        $this->assertSame(2500, $job->milk_millilitres);
    }

    public function test_an_admin_can_create_a_milk_job(): void
    {
        User::factory()->admin()->create([
            'email' => 'rider@bloodbikes.wales',
            'google_id' => null,
        ]);

        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => []]),
        ]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'milkMillilitres' => 4000])
            ->assertCreated()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('milkMillilitres', 4000);
    }

    public function test_a_rider_cannot_create_a_milk_job(): void
    {
        $this->fakeDirectory($this->volunteer('Rider'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertForbidden();

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_milk_job_without_quantity_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'milk'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'milk', 'milkMillilitres' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_standard_job_with_milk_quantity_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'standard', 'milkMillilitres' => 2500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'milkMillilitres' => 2500])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_an_unknown_job_type_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'urgent'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobType']);
    }

    /**
     * @param  array<string, mixed>|int|float|string  $millilitres
     */
    #[DataProvider('invalidMilkMillilitres')]
    public function test_invalid_milk_millilitres_are_rejected(mixed $millilitres): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'milk', 'milkMillilitres' => $millilitres])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function invalidMilkMillilitres(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'not a number' => ['lots'],
            'over the limit' => [JobType::MAX_MILK_MILLILITRES + 1],
            'not an integer' => [2.5],
        ];
    }

    public function test_milk_millilitres_that_litres_could_not_store_are_accepted(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'milkMillilitres' => 175])
            ->assertCreated()
            ->assertJsonPath('milkMillilitres', 175);
    }

    public function test_milk_millilitres_at_the_upper_limit_are_accepted(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'milkMillilitres' => JobType::MAX_MILK_MILLILITRES])
            ->assertCreated()
            ->assertJsonPath('milkMillilitres', JobType::MAX_MILK_MILLILITRES);
    }

    public function test_a_milk_job_stores_and_returns_the_mothers_contact(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertCreated()
            ->assertJsonPath('mother.name', 'Megan Evans')
            ->assertJsonPath('mother.phone', '07700900101')
            ->assertJsonPath('mother.secondaryPhone', '02920180000');

        $this->assertDatabaseHas('parties', [
            'name' => 'Megan Evans',
            'phone' => '07700900101',
        ]);
    }

    public function test_the_mothers_second_phone_is_optional(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        unset($payload['mother']['secondaryPhone']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('mother.phone', '07700900101')
            ->assertJsonPath('mother.secondaryPhone', null);

        foreach ([null, '', '   '] as $blank) {
            $payload['mother']['secondaryPhone'] = $blank;

            $this->withToken('valid-token')
                ->postJson('/api/jobs', $payload)
                ->assertCreated()
                ->assertJsonPath('mother.secondaryPhone', null);
        }

        $this->assertDatabaseMissing('parties', ['phone_secondary' => '']);
    }

    public function test_an_admin_can_create_a_milk_job_and_sees_the_mothers_contact(): void
    {
        User::factory()->admin()->create([
            'email' => 'rider@bloodbikes.wales',
            'google_id' => null,
        ]);

        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => []]),
        ]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertCreated()
            ->assertJsonPath('mother.name', 'Megan Evans');
    }

    public function test_a_milk_job_created_without_a_schedule_needs_the_mother_to_be_called(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertCreated()
            ->assertJsonPath('needsMotherContact', true)
            ->assertJsonPath('scheduledCollectionAt', null);

        $this->assertDatabaseHas('delivery_requests', ['scheduled_collection_at' => null]);
    }

    public function test_a_milk_job_can_be_created_already_scheduled_and_the_offset_is_normalised_to_utc(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $at = now()->addDays(5)->startOfHour()->setTimezone('Europe/Paris');

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'scheduledCollectionAt' => $at->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('needsMotherContact', false)
            ->assertJsonPath('scheduledCollectionAt', $at->utc()->toIso8601String());

        $this->assertSame(
            $at->utc()->format('Y-m-d H:i:s'),
            DeliveryJob::query()->firstOrFail()->scheduled_collection_at->format('Y-m-d H:i:s'),
        );
    }

    public function test_a_milk_job_cannot_be_created_with_a_time_that_has_passed(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'scheduledCollectionAt' => now()->subHour()->toIso8601String()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduledCollectionAt']);

        $this->assertDatabaseCount('delivery_legs', 0);
    }

    public function test_a_standard_job_never_needs_the_mother_to_be_called_and_may_carry_a_time(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('needsMotherContact', false)
            ->assertJsonPath('scheduledCollectionAt', null);

        $past = now()->subDay()->startOfHour();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'scheduledCollectionAt' => $past->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('scheduledCollectionAt', $past->utc()->toIso8601String());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function jobTypeProvider(): array
    {
        return [
            'standard job' => ['standard'],
            'milk job' => ['milk'],
        ];
    }

    #[DataProvider('jobTypeProvider')]
    public function test_a_future_job_is_created_new_and_unallocated_with_nobody_on_shift(string $type): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->assertSame(0, OperationalShift::query()->count());

        $at = now()->addWeek()->startOfHour();
        $payload = $type === 'milk' ? $this->milkPayload() : $this->validPayload();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$payload, 'scheduledCollectionAt' => $at->toIso8601String()])
            ->assertCreated()
            ->assertJsonPath('status', JobStatus::New->value)
            ->assertJsonPath('scheduledCollectionAt', $at->utc()->toIso8601String())
            ->assertJsonPath('allocatedRider', null)
            ->assertJsonMissingPath('errors')
            ->assertJsonMissingPath('message');

        $job = DeliveryJob::query()->firstOrFail();

        $this->assertSame(JobStatus::New, $job->status);
        $this->assertNull($job->operational_shift_id);
        $this->assertNull($job->allocated_at);
        $this->assertSame(0, OperationalShift::query()->count());
    }

    public function test_a_future_job_is_never_allocated_implicitly_and_allocating_needs_an_active_shift(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $id = $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'scheduledCollectionAt' => now()->addWeek()->toIso8601String()])
            ->assertCreated()
            ->json('id');

        $loggedOff = OperationalShift::factory()->loggedOff()->create();

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/allocate", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shiftId']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/allocate", ['shiftId' => (string) Str::uuid()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shiftId']);

        $this->withToken('valid-token')
            ->postJson("/api/jobs/{$id}/actions/allocate", ['shiftId' => $loggedOff->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shiftId']);

        $job = DeliveryJob::query()->findOrFail($id);

        $this->assertSame(JobStatus::New, $job->status);
        $this->assertNull($job->operational_shift_id);
    }

    public function test_a_blank_or_invalid_schedule_is_treated_as_none_or_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'scheduledCollectionAt' => '  '])
            ->assertCreated()
            ->assertJsonPath('needsMotherContact', true);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'scheduledCollectionAt' => 'soon'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scheduledCollectionAt']);
    }

    public function test_a_milk_job_mother_without_name_or_phone_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        $payload['mother']['name'] = '';
        $payload['mother']['phone'] = null;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother.name', 'mother.phone'])
            ->assertJsonMissingValidationErrors(['mother.secondaryPhone']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_bereavement_milk_job_is_stored_and_returned(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'isBereavement' => true])
            ->assertCreated()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('isBereavement', true);

        $this->assertDatabaseHas('delivery_requests', [
            'reference' => 'JB-0001',
            'job_type' => 'milk',
            'is_bereavement' => true,
        ]);
    }

    public function test_an_admin_can_create_a_bereavement_milk_job(): void
    {
        User::factory()->admin()->create([
            'email' => 'rider@bloodbikes.wales',
            'google_id' => null,
        ]);

        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => []]),
        ]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'isBereavement' => true])
            ->assertCreated()
            ->assertJsonPath('isBereavement', true);
    }

    #[DataProvider('bereavementOffProvider')]
    public function test_a_milk_job_is_not_a_bereavement_unless_asked(bool $send, mixed $value): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        if ($send) {
            $payload['isBereavement'] = $value;
        }

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('isBereavement', false);

        $this->assertDatabaseHas('delivery_requests', ['reference' => 'JB-0001', 'is_bereavement' => false]);
    }

    /**
     * @return array<string, array{bool, mixed}>
     */
    public static function bereavementOffProvider(): array
    {
        return [
            'omitted' => [false, null],
            'false' => [true, false],
            'null' => [true, null],
            'blank' => [true, ''],
            'zero' => [true, 0],
        ];
    }

    public function test_an_omitted_flag_on_a_standard_job_defaults_to_false(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('jobType', 'standard')
            ->assertJsonPath('isBereavement', false);

        $this->assertDatabaseHas('delivery_requests', ['reference' => 'JB-0001', 'is_bereavement' => false]);
    }

    public function test_an_explicit_false_on_a_standard_job_is_accepted(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'standard', 'isBereavement' => false])
            ->assertCreated()
            ->assertJsonPath('isBereavement', false);
    }

    public function test_a_bereavement_on_a_standard_job_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'standard', 'isBereavement' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isBereavement'])
            ->assertJson(['errors' => ['isBereavement' => ['Bereavement can only be recorded on a milk job with a mother.']]]);

        // The deployed SPA sends no jobType at all, which means standard.
        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'isBereavement' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isBereavement']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_non_boolean_bereavement_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'isBereavement' => 'maybe'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isBereavement']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    #[DataProvider('invalidPhoneProvider')]
    public function test_an_invalid_mother_phone_is_rejected(?string $phone): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        $payload['mother']['phone'] = $phone;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother.phone']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    #[DataProvider('validPhoneProvider')]
    public function test_valid_uk_numbers_are_accepted_for_both_mother_phones(string $phone): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        $payload['mother']['phone'] = $phone;
        $payload['mother']['secondaryPhone'] = $phone;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('mother.phone', UkPhoneNumber::canonical($phone))
            ->assertJsonPath('mother.secondaryPhone', UkPhoneNumber::canonical($phone));
    }

    #[DataProvider('invalidNonBlankPhoneProvider')]
    public function test_an_invalid_second_mother_phone_is_rejected_when_not_blank(string $phone): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        $payload['mother']['secondaryPhone'] = $phone;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother.secondaryPhone'])
            ->assertJson([
                'errors' => [
                    'mother.secondaryPhone' => ['Enter a valid UK phone number, for example 029 2074 7747'],
                ],
            ]);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_standard_job_with_a_mother_object_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $mother = $this->milkPayload()['mother'];

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'jobType' => 'standard', 'mother' => $mother])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother']);

        // The deployed SPA sends no jobType, which means standard.
        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'mother' => $mother])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_a_standard_job_returns_no_mother_and_stores_none(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->validPayload(), 'mother' => null])
            ->assertCreated()
            ->assertJsonPath('mother', null);

        $this->assertDatabaseMissing('milk_job_details', [
            'delivery_request_id' => DeliveryJob::query()->value('request_id'),
        ]);
    }

    public function test_a_mother_that_is_not_an_object_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$this->milkPayload(), 'mother' => 'Megan'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother']);
    }

    public function test_locations_missing_a_place_id_are_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        unset($payload['collection']['placeId']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.placeId'])
            ->assertJson([
                'errors' => [
                    'collection.placeId' => [
                        'Collection location must include a Google Place ID.',
                    ],
                ],
            ]);
    }

    public function test_locations_missing_coordinates_are_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        unset($payload['delivery']['latitude'], $payload['delivery']['longitude']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery.latitude', 'delivery.longitude']);
    }

    public function test_locations_missing_an_address_are_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        unset($payload['collection']['address']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.address']);
    }

    public function test_snake_case_location_aliases_are_accepted(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection'] = [
            'place_id' => 'ChIJCollectionPlaceId0001',
            'address' => 'University Hospital of Wales, Cardiff CF14 4XW',
            'lat' => 51.5068,
            'lng' => -3.19,
        ];
        $payload['service_areas'] = ['E'];
        unset($payload['serviceAreas']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.placeId', 'ChIJCollectionPlaceId0001');
    }

    public function test_postcodes_are_stored_on_the_places_and_returned(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['postcode'] = '  CF14 4XW ';
        $payload['delivery']['postcode'] = 'CF72 8XR';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.postcode', 'CF14 4XW')
            ->assertJsonPath('delivery.postcode', 'CF72 8XR');

        $this->assertDatabaseHas('places', [
            'external_id' => 'ChIJCollectionPlaceId0001',
            'postcode' => 'CF14 4XW',
        ]);
        $this->assertDatabaseHas('places', [
            'external_id' => 'ChIJDeliveryPlaceId0001',
            'postcode' => 'CF72 8XR',
        ]);
    }

    public function test_omitting_postcodes_returns_null_and_still_succeeds(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('collection.postcode', null)
            ->assertJsonPath('delivery.postcode', null);

        $this->assertDatabaseHas('places', [
            'external_id' => 'ChIJCollectionPlaceId0001',
            'postcode' => null,
        ]);
    }

    public function test_blank_postcodes_are_stored_as_null(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['postcode'] = '   ';
        $payload['delivery']['postcode'] = null;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.postcode', null)
            ->assertJsonPath('delivery.postcode', null);
    }

    public function test_postcodes_longer_than_10_characters_are_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['postcode'] = str_repeat('A', 11);
        $payload['delivery']['postcode'] = str_repeat('B', 11);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.postcode', 'delivery.postcode']);
    }

    public function test_a_later_job_without_a_postcode_keeps_the_postcode_already_stored_for_the_place(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['postcode'] = 'CF14 4XW';

        $this->withToken('valid-token')->postJson('/api/jobs', $payload)->assertCreated();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('collection.postcode', 'CF14 4XW');

        $this->assertSame(1, Place::query()->where('external_id', 'ChIJCollectionPlaceId0001')->count());
    }

    public function test_notes_are_stored_on_the_job_and_not_copied_to_the_next_job_at_the_same_place(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['notes'] = '  path lab  ';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.notes', 'path lab')
            ->assertJsonPath('delivery.notes', null);

        $this->assertDatabaseHas('delivery_legs', [
            'reference' => 'JB-0001',
            'collection_notes' => 'path lab',
            'delivery_notes' => null,
        ]);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('reference', 'JB-0002')
            ->assertJsonPath('collection.placeId', 'ChIJCollectionPlaceId0001')
            ->assertJsonPath('collection.notes', null)
            ->assertJsonPath('delivery.notes', null);

        $this->assertSame(1, Place::query()->where('external_id', 'ChIJCollectionPlaceId0001')->count());
    }

    public function test_blank_notes_are_stored_as_null(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['notes'] = '   ';
        $payload['delivery']['notes'] = '';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.notes', null)
            ->assertJsonPath('delivery.notes', null);
    }

    public function test_notes_longer_than_500_characters_are_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['notes'] = str_repeat('a', 501);
        $payload['delivery']['notes'] = str_repeat('b', 501);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.notes', 'delivery.notes']);
    }

    public function test_notes_of_exactly_500_characters_are_accepted(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['delivery']['notes'] = str_repeat('b', 500);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('delivery.notes', str_repeat('b', 500));
    }

    public function test_a_job_with_one_estimate_stores_that_estimate_and_leaves_the_other_null(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['estimatedCollectionAt'] = '2026-11-20T09:30:00.000Z';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('estimatedCollectionAt', '2026-11-20T09:30:00+00:00')
            ->assertJsonPath('estimatedDeliveryAt', null);

        $job = DeliveryJob::query()->where('reference', 'JB-0001')->firstOrFail();
        $this->assertSame('2026-11-20 09:30:00', $job->estimated_collection_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($job->estimated_delivery_at);
        $this->assertNull($job->collected_at);
        $this->assertNull($job->delivered_at);
    }

    public function test_a_job_with_both_estimates_stores_both_in_utc(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['estimatedCollectionAt'] = '2026-06-20T10:30:00+01:00';
        $payload['estimatedDeliveryAt'] = '2026-06-20T12:00:00+01:00';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('estimatedCollectionAt', '2026-06-20T09:30:00+00:00')
            ->assertJsonPath('estimatedDeliveryAt', '2026-06-20T11:00:00+00:00');
    }

    public function test_a_job_with_no_estimates_leaves_both_columns_null(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('estimatedCollectionAt', null)
            ->assertJsonPath('estimatedDeliveryAt', null);

        $this->assertDatabaseHas('delivery_legs', [
            'reference' => 'JB-0001',
            'estimated_collection_at' => null,
            'estimated_delivery_at' => null,
        ]);
    }

    public function test_blank_or_null_estimates_are_stored_as_null(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['estimatedCollectionAt'] = '';
        $payload['estimatedDeliveryAt'] = null;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('estimatedCollectionAt', null)
            ->assertJsonPath('estimatedDeliveryAt', null);
    }

    public function test_an_invalid_estimate_is_rejected(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['estimatedCollectionAt'] = 'half past nine';
        $payload['estimatedDeliveryAt'] = ['2026-11-20T09:30:00Z'];

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['estimatedCollectionAt', 'estimatedDeliveryAt']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    #[DataProvider('validPhoneProvider')]
    public function test_valid_uk_phone_numbers_are_stored_without_spaces(string $phone): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['sender']['phone'] = $phone;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('sender.phone', UkPhoneNumber::canonical($phone));
    }

    #[DataProvider('invalidPhoneProvider')]
    public function test_invalid_phone_numbers_are_rejected(?string $phone): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['sender']['phone'] = $phone;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['sender.phone']);

        $this->assertSame(0, DeliveryJob::query()->count());
    }

    public function test_an_invalid_phone_number_gets_the_uk_phone_message(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['sender']['phone'] = 'abc';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJson([
                'errors' => [
                    'sender.phone' => ['Enter a valid UK phone number, for example 029 2074 7747'],
                ],
            ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validPhoneProvider(): array
    {
        return [
            'landline, no spaces' => ['02920747747'],
            'landline, spaces' => ['029 2074 7747'],
            'landline, +44' => ['+44 29 2074 7747'],
            'mobile' => ['07700 900101'],
            'brackets and hyphens' => ['(029) 2074-7747'],
            'ten digits' => ['0800 123 456'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidNonBlankPhoneProvider(): array
    {
        return array_filter(
            self::invalidPhoneProvider(),
            static fn (array $case): bool => $case[0] !== null && $case[0] !== '',
        );
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function invalidPhoneProvider(): array
    {
        return [
            'letters' => ['abc'],
            'letters in number' => ['029 2074 77AB'],
            'too short' => ['123'],
            'too long' => ['0292074774712345'],
            'nine digits' => ['029207477'],
            'twelve digits' => ['029207477471'],
            'no leading zero' => ['2920747747'],
            'international' => ['+1 202 555 0143'],
            'empty' => [''],
            'missing' => [null],
        ];
    }

    public function test_milk_contents_are_only_for_milk_jobs(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'jobType' => 'standard',
                'contents' => 'Milk',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contents' => 'Milk transfers must be booked as milk jobs.']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->validPayload(),
                'jobType' => 'standard',
                'contents' => 'Milk',
                'milkMillilitres' => 1500,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['milkMillilitres']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->milkPayload(),
                'contents' => 'Samples - Bloods',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['contents']);
    }

    public function test_milk_job_can_be_created_without_a_mother(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->milkPayload();
        unset($payload['mother']);

        $response = $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('jobType', 'milk')
            ->assertJsonPath('milkMillilitres', 2500)
            ->assertJsonPath('mother', null)
            ->assertJsonPath('isBereavement', false)
            ->assertJsonPath('hasMother', false)
            ->assertJsonPath('needsMotherContact', false);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->milkPayload())
            ->assertCreated()
            ->assertJsonPath('hasMother', true);

        $this->assertDatabaseHas('milk_job_details', [
            'delivery_request_id' => $response->json('id'),
            'mother_party_id' => null,
        ]);
    }

    public function test_milk_job_with_a_blank_mother_is_treated_as_no_mother(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->milkPayload(),
                'mother' => ['name' => '  ', 'phone' => '', 'secondaryPhone' => null],
            ])
            ->assertCreated()
            ->assertJsonPath('mother', null);
    }

    public function test_milk_job_rejects_a_partial_mother_and_bereavement_without_a_mother(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [
                ...$this->milkPayload(),
                'mother' => ['name' => 'Megan Evans'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mother.phone']);

        $payload = $this->milkPayload();
        unset($payload['mother']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs', [...$payload, 'isBereavement' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isBereavement']);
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
                'secondaryPhone' => '029 2018 0000',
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
    private function volunteer(string $roleName): array
    {
        return [
            'id' => 100001,
            'name' => 'Alex Morgan',
            'roles' => [
                ['role' => ['id' => 5001, 'name' => $roleName]],
            ],
            'volunteer_properties' => [
                ['volunteer_property' => ['name' => 'Email', 'value' => 'rider@bloodbikes.wales']],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|list<array<string, mixed>>  $volunteers
     */
    private function fakeDirectory(array $volunteers): void
    {
        $list = [$volunteers];
        if (array_is_list($volunteers)) {
            $list = $volunteers;
        }

        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => $list]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function mockVerifiedClaims(array $overrides = []): void
    {
        $claims = array_filter(array_merge([
            'sub' => 'google-sub-123',
            'email' => 'rider@bloodbikes.wales',
            'email_verified' => true,
            'hd' => 'bloodbikes.wales',
            'name' => 'Test Rider',
        ], $overrides), fn ($value) => $value !== null);

        $this->mock(GoogleIdTokenVerifier::class, function ($mock) use ($claims) {
            $mock->shouldReceive('verify')
                ->with('valid-token')
                ->andReturn($claims);
        });
    }
}
