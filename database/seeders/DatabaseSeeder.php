<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $this->call(OutboundPostcodeAreaSeeder::class);
        $this->call(BikeSeeder::class);
        $this->call(ServiceAreaThreeRingsRoleSeeder::class);
        $this->call(JobContentTypeSeeder::class);
        $this->call(CancellationReasonSeeder::class);
        $this->call(BloodBikeGroupSeeder::class);
    }
}
