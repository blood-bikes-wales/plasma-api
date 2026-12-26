<?php

namespace Tests\Feature;

use App\Models\BloodBikeGroup;
use App\Models\JobContentType;
use App\Models\ScheduledJobSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsServiceAreas;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class ScheduledJobScheduleTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;
    use SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
        $this->seedServiceAreas();

        // 'Samples - Bloods' and 'Other' already exist (active) via the
        // job_content_types migration's starter list. Only add the inactive
        // one this test needs.
        JobContentType::query()->create(['name' => 'Retired thing', 'active' => false, 'sort_order' => 99]);
    }

    public function test_unauthenticated_requests_are_denied(): void
    {
        $schedule = ScheduledJobSchedule::factory()->create();

        $this->getJson('/api/jobs/recurring')->assertUnauthorized();
        $this->postJson('/api/jobs/recurring', [])->assertUnauthorized();
        $this->getJson("/api/jobs/recurring/{$schedule->id}")->assertUnauthorized();
        $this->patchJson("/api/jobs/recurring/{$schedule->id}", [])->assertUnauthorized();
        $this->deleteJson("/api/jobs/recurring/{$schedule->id}")->assertUnauthorized();
    }

    #[DataProvider('rolesThatCannotManageSchedules')]
    public function test_every_role_except_trustee_and_admin_is_forbidden(string $role): void
    {
        $schedule = ScheduledJobSchedule::factory()->create();

        $this->signInAs($role);

        $this->withToken('valid-token')->getJson('/api/jobs/recurring')->assertForbidden();
        $this->withToken('valid-token')->postJson('/api/jobs/recurring', [])->assertForbidden();
        $this->withToken('valid-token')
            ->getJson("/api/jobs/recurring/{$schedule->id}")
            ->assertForbidden();
        $this->withToken('valid-token')
            ->patchJson("/api/jobs/recurring/{$schedule->id}", ['active' => false])
            ->assertForbidden();
        $this->withToken('valid-token')
            ->deleteJson("/api/jobs/recurring/{$schedule->id}")
            ->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rolesThatCannotManageSchedules(): array
    {
        return [
            'rider' => ['Rider'],
            'driver' => ['Driver'],
            'controller' => ['Controller'],
        ];
    }

    public function test_a_trustee_can_create_a_standard_and_a_milk_fixed_job(): void
    {
        $this->signInAs('Trustee');

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $this->validPayload())
            ->assertCreated()
            ->json();

        $this->assertSame('Weekday milk and samples run', $created['name']);
        $this->assertTrue($created['active']);
        $this->assertSame(
            ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            $created['recurrence']['days'],
        );
        $this->assertFalse($created['recurrence']['bankHolidays']);
        $this->assertSame(['E'], $created['serviceAreas']);
        $this->assertCount(2, $created['jobs']);

        $standard = $created['jobs'][0];
        $this->assertSame('standard', $standard['jobType']);
        $this->assertSame('Samples - Bloods', $standard['contents']);
        $this->assertSame('Dr Patel', $standard['sender']['name']);
        $this->assertNull($standard['mother']);

        $milk = $created['jobs'][1];
        $this->assertSame('milk', $milk['jobType']);
        $this->assertSame(2500, $milk['milkMillilitres']);
        $this->assertSame('Jane Doe', $milk['mother']['name']);
    }

    public function test_a_single_date_satisfies_the_recurrence_requirement_without_any_day(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['runsDays'] = [];
        $payload['runsOnDate'] = '2027-01-01';

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertCreated()
            ->assertJsonPath('recurrence.onDate', '2027-01-01')
            ->assertJsonPath('recurrence.days', []);
    }

    public function test_individual_days_can_be_chosen_without_a_weekday_bundle(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['runsDays'] = ['monday', 'wednesday', 'sunday'];

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertCreated()
            ->json();

        $this->assertSame(['monday', 'wednesday', 'sunday'], $created['recurrence']['days']);
    }

    public function test_no_recurrence_at_all_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['runsDays'] = [];

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['runsDays']);
    }

    public function test_an_unknown_day_slug_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['runsDays'] = ['monday', 'moonday'];

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['runsDays.1']);
    }

    public function test_milk_job_without_milk_millilitres_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        unset($payload['jobs'][1]['milkMillilitres']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.1.milkMillilitres']);
    }

    public function test_standard_job_cannot_carry_milk_millilitres(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['jobs'][0]['milkMillilitres'] = 1000;

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.0.milkMillilitres']);
    }

    public function test_other_contents_requires_a_description(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['jobs'][0]['contents'] = 'Other';
        unset($payload['jobs'][0]['otherContents']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.0.otherContents']);
    }

    public function test_an_inactive_content_type_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['jobs'][0]['contents'] = 'Retired thing';

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.0.contents']);
    }

    public function test_a_retired_blood_bike_group_is_rejected(): void
    {
        $retired = BloodBikeGroup::factory()->inactive()->create();

        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['jobs'][0]['collection']['bloodBikeGroupId'] = $retired->id;

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.0.collection.bloodBikeGroupId']);
    }

    public function test_an_invalid_pickup_time_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        $payload['jobs'][0]['pickupTime'] = 'soon';

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.0.pickupTime']);
    }

    public function test_a_missing_pickup_time_is_rejected(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        unset($payload['jobs'][1]['pickupTime']);

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['jobs.1.pickupTime' => 'Enter a pickup time.']);
    }

    public function test_a_trustee_can_list_update_and_delete(): void
    {
        $this->signInAs('Trustee');

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $this->validPayload())
            ->assertCreated()
            ->json();

        $this->withToken('valid-token')
            ->getJson('/api/jobs/recurring')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $created['id']);

        $this->withToken('valid-token')
            ->getJson("/api/jobs/recurring/{$created['id']}")
            ->assertOk()
            ->assertJsonPath('name', 'Weekday milk and samples run');

        $this->withToken('valid-token')
            ->patchJson("/api/jobs/recurring/{$created['id']}", ['active' => false])
            ->assertOk()
            ->assertJsonPath('active', false)
            ->assertJsonCount(2, 'jobs');

        $this->withToken('valid-token')
            ->deleteJson("/api/jobs/recurring/{$created['id']}")
            ->assertNoContent();

        $this->withToken('valid-token')
            ->getJson("/api/jobs/recurring/{$created['id']}")
            ->assertNotFound();
    }

    public function test_updating_the_jobs_list_fully_replaces_the_fixed_jobs(): void
    {
        $this->signInAs('Trustee');

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $this->validPayload())
            ->assertCreated()
            ->json();

        $replacement = $this->validPayload();
        $replacement['jobs'] = [$replacement['jobs'][0]];

        $updated = $this->withToken('valid-token')
            ->patchJson("/api/jobs/recurring/{$created['id']}", $replacement)
            ->assertOk()
            ->json();

        $this->assertCount(1, $updated['jobs']);
    }

    private function signInAs(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }

    public function test_scheduled_milk_contents_are_only_for_milk_jobs(): void
    {
        $this->signInAs('Trustee');

        $standardWithMilk = $this->validPayload();
        $standardWithMilk['jobs'][0]['contents'] = 'Milk';

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $standardWithMilk)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs.0.contents' => 'Milk transfers must be booked as milk jobs.']);

        $milkWithBloods = $this->validPayload();
        $milkWithBloods['jobs'][1]['contents'] = 'Samples - Bloods';

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $milkWithBloods)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs.1.contents']);
    }

    public function test_scheduled_milk_job_can_have_no_mother(): void
    {
        $this->signInAs('Trustee');

        $payload = $this->validPayload();
        unset($payload['jobs'][1]['mother']);
        $payload['jobs'][1]['isBereavement'] = false;

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertCreated()
            ->assertJsonPath('jobs.1.jobType', 'milk')
            ->assertJsonPath('jobs.1.mother', null);

        $partial = $this->validPayload();
        $partial['jobs'][1]['mother'] = ['name' => 'Megan Evans'];

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $partial)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs.1.mother.phone']);

        $bereavement = $this->validPayload();
        unset($bereavement['jobs'][1]['mother']);
        $bereavement['jobs'][1]['isBereavement'] = true;

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $bereavement)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs.1.isBereavement']);
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'name' => 'Weekday milk and samples run',
            'serviceAreas' => ['E'],
            'runsDays' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            'rotaTitle' => 'North Wales',
            'jobs' => [
                [
                    'jobType' => 'standard',
                    'pickupTime' => '09:00',
                    'sender' => [
                        'name' => 'Dr Patel',
                        'phone' => '029 2074 7747',
                        'organisation' => 'UHW',
                    ],
                    'collection' => [
                        'placeId' => 'ChIJcollection1',
                        'address' => '1 Collection Street, Cardiff',
                        'latitude' => 51.48,
                        'longitude' => -3.18,
                    ],
                    'delivery' => [
                        'placeId' => 'ChIJdelivery1',
                        'address' => '1 Delivery Street, Cardiff',
                        'latitude' => 51.49,
                        'longitude' => -3.19,
                    ],
                    'contents' => 'Samples - Bloods',
                ],
                [
                    'jobType' => 'milk',
                    'pickupTime' => '14:30',
                    'milkMillilitres' => 2500,
                    'sender' => [
                        'name' => 'Nurse Jones',
                        'phone' => '029 2074 7748',
                    ],
                    'mother' => [
                        'name' => 'Jane Doe',
                        'phone' => '07700 900101',
                    ],
                    'collection' => [
                        'placeId' => 'ChIJcollection2',
                        'address' => '2 Collection Street, Cardiff',
                        'latitude' => 51.50,
                        'longitude' => -3.20,
                    ],
                    'delivery' => [
                        'placeId' => 'ChIJdelivery2',
                        'address' => '2 Delivery Street, Cardiff',
                        'latitude' => 51.51,
                        'longitude' => -3.21,
                    ],
                    'contents' => 'Milk',
                ],
            ],
        ];
    }
}
