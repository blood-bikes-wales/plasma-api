<?php

namespace Tests\Feature;

use App\Models\DeliveryJob;
use App\Models\JobContentType;
use App\Models\Place;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

class What3wordsLocationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;
    use SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
        $this->seedServiceAreas();
        $this->configureWhat3words();

        JobContentType::query()->firstOrCreate(
            ['name' => 'Blood samples'],
            ['active' => true, 'sort_order' => 1],
        );
        JobContentType::query()->firstOrCreate(
            ['name' => 'Samples - Bloods'],
            ['active' => true, 'sort_order' => 2],
        );
    }

    public function test_creating_a_job_derives_words_and_ignores_the_clients(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $payload = $this->jobPayload();
        $payload['collection'] = $this->mapLocation('client.wrong.words');

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.placeId', 'w3w:filled.count.soap')
            ->assertJsonPath('collection.what3words', 'filled.count.soap');

        $this->assertDatabaseHas('places', [
            'external_id' => 'w3w:filled.count.soap',
            'what3words' => 'filled.count.soap',
        ]);
        $this->assertSame(1, $this->what3wordsCallCount());
    }

    public function test_google_places_never_get_words_and_make_no_what3words_call(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $payload = $this->jobPayload();
        $payload['collection']['what3words'] = 'filled.count.soap';

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.what3words', null)
            ->assertJsonPath('delivery.what3words', null);

        $this->assertSame(0, $this->what3wordsCallCount());
        $this->assertDatabaseHas('places', [
            'external_id' => 'ChIJCollectionPlaceId0001',
            'what3words' => null,
        ]);
    }

    public function test_a_stored_map_place_is_reused_without_a_key(): void
    {
        config()->set('services.what3words.key', null);
        Place::factory()->what3words()->create([
            'address' => 'Near the farm gate',
            'latitude' => 51.520850,
            'longitude' => -3.195520,
        ]);
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $payload = $this->jobPayload();
        $payload['collection'] = $this->mapLocation('filled.count.soap');

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->assertJsonPath('collection.what3words', 'filled.count.soap');

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    public function test_a_new_map_location_is_rejected_when_what3words_is_unavailable(): void
    {
        config()->set('services.what3words.key', null);
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $payload = $this->jobPayload();
        $payload['collection'] = $this->mapLocation('filled.count.soap');

        $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['collection.placeId']);

        $this->assertSame(0, DeliveryJob::query()->count());
        $this->assertDatabaseMissing('places', ['external_id' => 'w3w:filled.count.soap']);
    }

    public function test_editing_to_a_map_location_records_words_in_history(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->jobPayload())
            ->assertCreated()
            ->json();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created['id'], [
                'revision' => $created['revision'],
                'collection' => $this->mapLocation('filled.count.soap'),
            ])
            ->assertOk()
            ->assertJsonPath('collection.what3words', 'filled.count.soap');

        $history = $this->withToken('valid-token')
            ->getJson('/api/jobs/'.$created['id'].'/edits')
            ->assertOk()
            ->json('data.0.changes');

        $collectionChange = collect($history)->firstWhere('field', 'collection.location');
        $this->assertSame('filled.count.soap', $collectionChange['next']['what3words'] ?? null);
    }

    public function test_a_notes_only_edit_makes_no_what3words_call(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->jobPayload())
            ->assertCreated()
            ->json();

        $this->withToken('valid-token')
            ->patchJson('/api/jobs/'.$created['id'], [
                'revision' => $created['revision'],
                'collection' => ['notes' => 'Ring the bell'],
            ])
            ->assertOk()
            ->assertJsonPath('collection.notes', 'Ring the bell');

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    public function test_relay_legs_keep_words(): void
    {
        $this->signInAs('Controller');
        $this->fakeWhat3words();

        $payload = $this->jobPayload();
        $payload['collection'] = $this->mapLocation('filled.count.soap');

        $created = $this->withToken('valid-token')
            ->postJson('/api/jobs', $payload)
            ->assertCreated()
            ->json();

        $relayed = $this->withToken('valid-token')
            ->postJson('/api/jobs/'.$created['id'].'/relay', [
                'rendezvousPoints' => [[
                    ...$this->mapLocation('filled.count.soap'),
                    'arrivesAt' => '2026-12-24T11:00:00Z',
                ]],
            ])
            ->assertOk()
            ->json();

        $this->assertSame('filled.count.soap', $relayed['legs'][0]['collection']['what3words']);
        $this->assertSame('filled.count.soap', $relayed['legs'][0]['delivery']['what3words']);
    }

    public function test_a_trustee_can_save_a_schedule_with_an_existing_map_place(): void
    {
        config()->set('services.what3words.key', null);
        Place::factory()->what3words()->create([
            'address' => 'Near the farm gate',
            'latitude' => 51.520850,
            'longitude' => -3.195520,
        ]);
        $this->fakeDirectory([$this->volunteer('Trustee')]);
        $this->mockVerifiedClaims();

        $payload = $this->schedulePayload();
        $payload['jobs'][0]['collection'] = $this->mapLocation('filled.count.soap');

        $this->withToken('valid-token')
            ->postJson('/api/jobs/recurring', $payload)
            ->assertCreated()
            ->assertJsonPath('jobs.0.collection.what3words', 'filled.count.soap')
            ->assertJsonPath('jobs.0.collection.placeId', 'w3w:filled.count.soap');

        $this->assertSame(0, $this->what3wordsCallCount());
    }

    private function configureWhat3words(): void
    {
        config()->set('services.what3words', [
            'key' => 'test-w3w-key',
            'base_url' => 'https://api.what3words.com/v3',
            'timeout_seconds' => 8,
            'requests_per_minute' => 120,
        ]);
    }

    private function fakeWhat3words(): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => [$this->volunteer('Controller')]]),
            'api.what3words.com/*' => Http::response([
                'country' => 'GB',
                'square' => [
                    'southwest' => ['lat' => 51.520833, 'lng' => -3.195543],
                    'northeast' => ['lat' => 51.520860, 'lng' => -3.195499],
                ],
                'nearestPlace' => 'Cardiff',
                'coordinates' => ['lat' => 51.520850, 'lng' => -3.195520],
                'words' => 'filled.count.soap',
                'language' => 'en',
            ]),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function jobPayload(): array
    {
        return [
            'sender' => [
                'name' => 'Dr Patel',
                'phone' => '029 2074 7747',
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
    private function mapLocation(string $words): array
    {
        return [
            'placeId' => 'w3w:'.$words,
            'address' => 'Near the farm gate',
            'latitude' => 51.520850,
            'longitude' => -3.195520,
            'what3words' => $words,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function schedulePayload(): array
    {
        return [
            'name' => 'Farm gate run',
            'serviceAreas' => ['E'],
            'runsDays' => ['monday'],
            'jobs' => [[
                'jobType' => 'standard',
                'pickupTime' => '09:00',
                'sender' => [
                    'name' => 'Dr Patel',
                    'phone' => '029 2074 7747',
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
            ]],
        ];
    }

    private function what3wordsCallCount(): int
    {
        return collect(Http::recorded())
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'api.what3words.com'))
            ->count();
    }

    private function signInAs(string $role): void
    {
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }
}
