<?php

namespace Tests\Feature;

use App\Models\Bike;
use App\Models\ServiceArea;
use Database\Seeders\BikeSeeder;
use Database\Seeders\OutboundPostcodeAreaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class BikeSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_fails_when_service_areas_are_missing(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot seed bikes: missing service areas A, C, E, M, NW, PE, PO, S, W.');

        try {
            $this->seed(BikeSeeder::class);
        } finally {
            $this->assertSame(0, Bike::query()->count());
        }
    }

    public function test_the_seeder_creates_the_fleet_with_areas_and_starting_mileage(): void
    {
        $this->seed(OutboundPostcodeAreaSeeder::class);
        $this->seed(BikeSeeder::class);

        $this->assertSame(count(BikeSeeder::BIKES), Bike::query()->count());

        foreach (BikeSeeder::BIKES as $expected) {
            $bike = Bike::query()
                ->with('serviceArea')
                ->where('registration', $expected['registration'])
                ->sole();

            $this->assertSame($expected['area'], $bike->serviceArea->code);
            $this->assertSame($expected['initial_mileage'], $bike->initial_mileage);
            $this->assertNull($bike->purchased_at);
            $this->assertNull($bike->retired_at);
        }

        $this->assertSame(0, Bike::query()->whereHas(
            'serviceArea',
            fn ($query) => $query->where('code', 'C'),
        )->count());

        $borrowed = Bike::query()->with('serviceArea')->where('registration', 'KW25 YMZ')->sole();
        $this->assertSame('NW', $borrowed->serviceArea->code);
        $this->assertSame(14681, $borrowed->initial_mileage);
    }

    public function test_the_seeder_is_idempotent(): void
    {
        $this->seed(OutboundPostcodeAreaSeeder::class);
        $this->seed(BikeSeeder::class);
        $this->seed(BikeSeeder::class);

        $this->assertSame(count(BikeSeeder::BIKES), Bike::query()->count());
        $this->assertSame(
            count(BikeSeeder::BIKES),
            Bike::query()->pluck('registration')->unique()->count(),
        );
    }

    public function test_the_seeder_leaves_an_existing_registration_unchanged(): void
    {
        $this->seed(OutboundPostcodeAreaSeeder::class);

        $east = ServiceArea::query()->where('code', 'E')->sole();
        Bike::factory()->create([
            'registration' => 'CX26 OXT',
            'service_area_id' => $east->id,
            'initial_mileage' => 111,
        ]);

        $this->seed(BikeSeeder::class);

        $kept = Bike::query()->with('serviceArea')->where('registration', 'CX26 OXT')->sole();
        $this->assertSame(111, $kept->initial_mileage);
        $this->assertSame('E', $kept->serviceArea->code);
        $this->assertSame(count(BikeSeeder::BIKES), Bike::query()->count());
    }

    public function test_the_seeder_treats_a_compact_registration_as_the_same_bike(): void
    {
        $this->seed(OutboundPostcodeAreaSeeder::class);

        $aber = ServiceArea::query()->where('code', 'A')->sole();
        Bike::factory()->create([
            'registration' => 'CX26OXT',
            'service_area_id' => $aber->id,
            'initial_mileage' => 222,
        ]);

        $this->seed(BikeSeeder::class);

        $this->assertSame(count(BikeSeeder::BIKES), Bike::query()->count());
        $this->assertFalse(Bike::query()->where('registration', 'CX26 OXT')->exists());

        $kept = Bike::query()->where('registration', 'CX26OXT')->sole();
        $this->assertSame(222, $kept->initial_mileage);
        $this->assertSame($aber->id, $kept->service_area_id);
    }
}
