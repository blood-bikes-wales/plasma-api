<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\BloodBikeGroupHandoffEnd;
use App\Models\BloodBikeGroup;
use App\Models\DeliveryRequestBloodBikeGroupHandoff;
use App\Models\JobContentType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\TestCase;

class BloodBikeGroupHandoffJobTest extends TestCase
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
    }

    public function test_create_stores_collection_and_delivery_group_handoffs(): void
    {
        $collectionGroup = BloodBikeGroup::factory()->create(['name' => 'Freewheelers']);
        $deliveryGroup = BloodBikeGroup::factory()->create(['name' => 'Northumbria']);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['bloodBikeGroupId'] = $collectionGroup->id;
        $payload['delivery']['bloodBikeGroupId'] = $deliveryGroup->id;

        $response = $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.bloodBikeGroup.id', $collectionGroup->id)
            ->assertJsonPath('collection.bloodBikeGroup.name', 'Freewheelers')
            ->assertJsonPath('delivery.bloodBikeGroup.id', $deliveryGroup->id)
            ->assertJsonPath('delivery.bloodBikeGroup.name', 'Northumbria');

        $jobId = $response->json('id');
        $this->assertDatabaseCount('delivery_request_blood_bike_group_handoffs', 2);
        $this->assertDatabaseHas('delivery_request_blood_bike_group_handoffs', [
            'delivery_request_id' => $jobId,
            'end' => BloodBikeGroupHandoffEnd::Collection->value,
            'blood_bike_group_id' => $collectionGroup->id,
            'name_snapshot' => 'Freewheelers',
        ]);
    }

    public function test_hospital_only_jobs_have_null_groups(): void
    {
        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->validPayload())
            ->assertCreated()
            ->assertJsonPath('collection.bloodBikeGroup', null)
            ->assertJsonPath('delivery.bloodBikeGroup', null);

        $this->assertSame(0, DeliveryRequestBloodBikeGroupHandoff::query()->count());
    }

    public function test_inactive_group_is_rejected_on_create(): void
    {
        $retired = BloodBikeGroup::factory()->inactive()->create(['name' => 'Retired Group']);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['collection']['bloodBikeGroupId'] = $retired->id;

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['collection.bloodBikeGroupId']);
    }

    public function test_retired_group_name_snapshot_still_shows_on_the_job(): void
    {
        $group = BloodBikeGroup::factory()->create(['name' => 'Freewheelers']);

        $this->fakeDirectory($this->volunteer('Controller'));
        $this->mockVerifiedClaims();

        $payload = $this->validPayload();
        $payload['delivery']['bloodBikeGroupId'] = $group->id;

        $jobId = $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->json('id');

        $group->update(['active' => false, 'name' => 'Renamed Later']);

        $this->withToken('valid-token')
            ->getJson("/api/jobs/{$jobId}")
            ->assertOk()
            ->assertJsonPath('delivery.bloodBikeGroup.id', $group->id)
            ->assertJsonPath('delivery.bloodBikeGroup.name', 'Freewheelers');
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'jobType' => 'standard',
            'sender' => [
                'name' => 'Dr Patel',
                'phone' => '029 2074 7747',
                'organisation' => 'University Hospital of Wales',
            ],
            'collection' => [
                'placeId' => 'ChIJCollectionPlaceId0001',
                'address' => 'University Hospital of Wales, Cardiff CF14 4XW',
                'postcode' => 'CF14 4XW',
                'latitude' => 51.5074,
                'longitude' => -3.1767,
            ],
            'delivery' => [
                'placeId' => 'ChIJDeliveryPlaceId0001',
                'address' => 'Morriston Hospital, Swansea SA6 6NL',
                'postcode' => 'SA6 6NL',
                'latitude' => 51.6847,
                'longitude' => -3.9327,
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
     * @param  array<string, mixed>  $volunteer
     */
    private function fakeDirectory(array $volunteer): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$volunteer]]),
        ]);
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
