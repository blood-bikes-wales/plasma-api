<?php

namespace Tests\Feature\Audit;

use App\Models\AuditLog;
use App\Models\JobContentType;
use App\Services\ThreeRings\ThreeRingsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsServiceAreas;
use Tests\Concerns\SignsInVolunteers;
use Tests\TestCase;

abstract class AuditTestCase extends TestCase
{
    use RefreshDatabase;
    use SeedsServiceAreas;
    use SignsInVolunteers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useThreeRingsConfig();
        $this->seedServiceAreas();

        JobContentType::query()->firstOrCreate(
            ['name' => 'Blood samples'],
            ['active' => true, 'sort_order' => 1],
        );
    }

    protected function signInAs(string $role): void
    {
        // The Three Rings client is a singleton holding the HTTP factory it was
        // built with, and directory responses are cached. A later role needs a
        // fresh client, a fresh fake, and an empty cache.
        Cache::flush();
        $factory = tap(new Factory, fn (Factory $factory) => $factory->preventStrayRequests());
        $this->app->instance(Factory::class, $factory);
        Http::swap($factory);
        $this->app->forgetInstance(ThreeRingsClient::class);
        $this->fakeDirectory([$this->volunteer($role)]);
        $this->mockVerifiedClaims();
    }

    /**
     * @return array<string, mixed>
     */
    protected function jobPayload(): array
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
                'postcode' => 'CF14 4XW',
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

    protected function createJob(): string
    {
        $this->signInAs('Controller');

        return $this->withToken('valid-token')
            ->postJson('/api/jobs', $this->jobPayload())
            ->assertCreated()
            ->json('id');
    }

    /**
     * @return list<string>
     */
    protected function actions(): array
    {
        return AuditLog::query()->orderBy('occurred_at')->orderBy('id')->pluck('action')->all();
    }

    protected function assertDetailsHidePersonalData(): void
    {
        $encoded = AuditLog::query()->get()->map(fn (AuditLog $log): string => json_encode($log->details))->implode(' ');

        foreach (['Dr Patel', '029 2074 7747', 'University Hospital', 'CF14 4XW', 'Royal Glamorgan'] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
    }
}
