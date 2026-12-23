<?php

namespace Tests\Feature;

use App\Contracts\GoogleIdTokenVerifier;
use App\Enums\BikeKeptAt;
use App\Models\Bike;
use App\Models\OperationalShift;
use App\Models\Rider;
use App\Models\ServiceArea;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BikeKeptAtHomeTest extends TestCase
{
    use RefreshDatabase;

    private const ALEX = 100001;

    private const MIKE = 100002;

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

        ServiceArea::query()->create([
            'code' => 'E',
            'full_name' => 'East',
            'three_rings_role' => 'Rider - East',
        ]);
    }

    public function test_the_rider_who_kept_the_bike_at_home_can_log_on_with_it(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Home, self::ALEX, 'Alex Morgan');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::ALEX,
                'bikeId' => $bike->id,
                'startMileage' => $bike->fresh()->currentMileage(),
            ])
            ->assertCreated()
            ->assertJsonPath('bikeId', $bike->id);
    }

    public function test_another_rider_cannot_log_on_with_a_bike_kept_at_home(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Home, self::MIKE, 'Mike Davies');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::ALEX,
                'bikeId' => $bike->id,
                'startMileage' => $bike->fresh()->currentMileage(),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bikeId'])
            ->assertJsonPath('errors.bikeId.0', 'This bike is kept at home overnight by Mike Davies. Only they can use it until it is returned to lockup.');

        $this->assertDatabaseMissing('operational_shifts', ['logged_off_at' => null]);
    }

    public function test_a_bike_logged_off_to_lockup_is_available_to_any_rider(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Lockup, self::MIKE, 'Mike Davies');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::ALEX,
                'bikeId' => $bike->id,
                'startMileage' => $bike->fresh()->currentMileage(),
            ])
            ->assertCreated();
    }

    public function test_only_the_latest_logoff_decides_where_the_bike_is(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Home, self::MIKE, 'Mike Davies');
        OperationalShift::factory()->loggedOff()->create([
            'rider_id' => $this->rider(self::MIKE, 'Mike Davies')->id,
            'bike_id' => $bike->id,
            'logged_on_at' => now()->subHour(),
            'bike_kept_at' => BikeKeptAt::Lockup,
        ]);

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::ALEX,
                'bikeId' => $bike->id,
                'startMileage' => $bike->fresh()->currentMileage(),
            ])
            ->assertCreated();
    }

    public function test_the_bike_list_shows_who_has_a_bike_at_home(): void
    {
        $home = $this->bikeLastKeptAt(BikeKeptAt::Home, self::MIKE, 'Mike Davies', 'AA11 AAA');
        $lockup = $this->bikeLastKeptAt(BikeKeptAt::Lockup, self::ALEX, 'Alex Morgan', 'BB22 BBB');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->getJson('/api/bikes')
            ->assertOk()
            ->assertJsonPath('data.0.id', $home->id)
            ->assertJsonPath('data.0.keptAt', 'home')
            ->assertJsonPath('data.0.keptAtHomeByRiderId', (string) self::MIKE)
            ->assertJsonPath('data.0.keptAtHomeByRiderName', 'Mike Davies')
            ->assertJsonPath('data.1.id', $lockup->id)
            ->assertJsonPath('data.1.keptAt', 'lockup')
            ->assertJsonPath('data.1.keptAtHomeByRiderId', null)
            ->assertJsonPath('data.1.keptAtHomeByRiderName', null);
    }

    public function test_a_controller_can_return_a_bike_to_lockup_so_any_rider_can_use_it(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Home, self::MIKE, 'Mike Davies');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson("/api/bikes/{$bike->id}/return-to-lockup")
            ->assertOk()
            ->assertJsonPath('id', $bike->id)
            ->assertJsonPath('keptAt', 'lockup')
            ->assertJsonPath('keptAtHomeByRiderId', null);

        $this->assertDatabaseMissing('operational_shifts', [
            'bike_id' => $bike->id,
            'bike_kept_at' => BikeKeptAt::Home->value,
        ]);

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson('/api/shifts/logon', [
                'riderId' => (string) self::ALEX,
                'bikeId' => $bike->id,
                'startMileage' => $bike->fresh()->currentMileage(),
            ])
            ->assertCreated();
    }

    public function test_returning_a_bike_that_is_not_at_home_is_rejected(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Lockup, self::MIKE, 'Mike Davies');

        $this->actingAsController();

        $this->withToken('valid-token')
            ->postJson("/api/bikes/{$bike->id}/return-to-lockup")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['bike']);
    }

    public function test_a_rider_cannot_return_a_bike_to_lockup(): void
    {
        $bike = $this->bikeLastKeptAt(BikeKeptAt::Home, self::MIKE, 'Mike Davies');

        $this->fakeDirectory([$this->riderVolunteer(self::ALEX, 'Alex Morgan', 'rider@bloodbikes.wales')]);
        $this->mockVerifiedClaims();

        $this->withToken('valid-token')
            ->postJson("/api/bikes/{$bike->id}/return-to-lockup")
            ->assertForbidden();

        $this->assertDatabaseHas('operational_shifts', [
            'bike_id' => $bike->id,
            'bike_kept_at' => BikeKeptAt::Home->value,
        ]);
    }

    private function bikeLastKeptAt(BikeKeptAt $keptAt, int $riderId, string $riderName, ?string $registration = null): Bike
    {
        $area = ServiceArea::query()->where('code', 'E')->firstOrFail();
        $bike = Bike::factory()->create(array_filter([
            'service_area_id' => $area->id,
            'registration' => $registration,
        ]));

        OperationalShift::factory()->loggedOff()->create([
            'rider_id' => $this->rider($riderId, $riderName)->id,
            'bike_id' => $bike->id,
            'logged_on_at' => now()->subHours(3),
            'bike_kept_at' => $keptAt,
        ]);

        return $bike;
    }

    private function rider(int $externalId, string $name): Rider
    {
        return Rider::query()->firstOrCreate(['external_id' => $externalId], ['name' => $name]);
    }

    private function actingAsController(): void
    {
        $this->fakeDirectory([
            [
                'id' => 100010,
                'name' => 'Test Controller',
                'roles' => [['role' => ['id' => 5002, 'name' => 'Controller']]],
                'volunteer_properties' => [
                    ['volunteer_property' => ['name' => 'Email', 'value' => 'rider@bloodbikes.wales']],
                ],
            ],
            $this->riderVolunteer(self::ALEX, 'Alex Morgan', 'alex@bloodbikes.wales'),
            $this->riderVolunteer(self::MIKE, 'Mike Davies', 'mike@bloodbikes.wales'),
        ]);
        $this->mockVerifiedClaims();
    }

    /**
     * @return array<string, mixed>
     */
    private function riderVolunteer(int $id, string $name, string $email): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'roles' => [
                ['role' => ['id' => 5001, 'name' => 'Rider']],
                ['role' => ['id' => 5003, 'name' => 'Rider - East']],
            ],
            'volunteer_properties' => [
                ['volunteer_property' => ['name' => 'Email', 'value' => $email]],
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $volunteers
     */
    private function fakeDirectory(array $volunteers): void
    {
        Http::fake([
            'www.3r.org.uk/directory.json*' => Http::response(['volunteers' => $volunteers]),
            'www.3r.org.uk/shift.json*' => Http::response(['shifts' => []]),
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
                    'name' => 'Test Rider',
                ]);
        });
    }
}
